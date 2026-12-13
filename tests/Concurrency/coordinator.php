<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Concurrency\Support\Assertions;
use Tests\Concurrency\Support\Cli;
use Tests\Concurrency\Support\Cleanup;
use Tests\Concurrency\Support\FixtureFactory;
use Tests\Concurrency\Support\Manifest;
use Tests\Concurrency\Support\PostgresGate;
use Tests\Concurrency\Support\StagingGuard;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';
require_once __DIR__.'/Support/Cli.php';

/*
|--------------------------------------------------------------------------
| Concurrency coordinator
|--------------------------------------------------------------------------
|
| Creates fixtures, holds the cases row lock, spawns two independent PHP
| workers, proves both are blocked by that lock, then releases and evaluates.
|
*/

$options = Cli::options($argv);

$scenarioName = $options['scenario'] ?? null;
$scenarios = require __DIR__.'/scenarios.php';

if ($scenarioName === null || ! isset($scenarios[$scenarioName])) {
    fwrite(STDERR, "Skenario tidak dikenal. Pilihan: ".implode(', ', array_keys($scenarios))."\n");
    exit(3);
}

$order = $options['order'] ?? 'ab';
if (! in_array($order, ['ab', 'ba', 'simultaneous'], true)) {
    fwrite(STDERR, "Order harus ab, ba, atau simultaneous.\n");
    exit(3);
}

$iterations = max(1, Cli::intOption($options, 'iterations', 1));
$timeoutMs = max(5, Cli::intOption($options, 'timeout', 30)) * 1000;
$keep = array_key_exists('keep', $options);
$manifestRoot = $options['manifest-dir'] ?? __DIR__.'/manifests';

$currentRun = null;
$resultWritten = false;

// Last-resort net for fatal errors that bypass Throwable handling. It only
// writes when the normal per-iteration write never happened.
register_shutdown_function(function () use (&$currentRun, &$resultWritten): void {
    if ($resultWritten || $currentRun === null) {
        return;
    }

    $last = error_get_last();
    $fatalTypes = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    if ($last === null || (($last['type'] ?? 0) & $fatalTypes) === 0) {
        return;
    }

    conc_write_result($currentRun['run_dir'], [
        'run_id' => $currentRun['run_id'],
        'scenario' => $currentRun['scenario'],
        'order' => $currentRun['order'],
        'generated_at' => date(DATE_ATOM),
        'verdict' => [
            'status' => 'INCONCLUSIVE',
            'checks' => [[
                'name' => 'harness menyelesaikan skenario',
                'ok' => false,
                'actual' => 'fatal shutdown',
            ]],
        ],
        'exception' => [
            'class' => 'FatalError',
            'message' => (string) ($last['message'] ?? ''),
            'file' => (string) ($last['file'] ?? ''),
            'line' => (int) ($last['line'] ?? 0),
        ],
        'diagnostic' => $last,
        'workers' => [],
        'overlap' => null,
        'wait_seconds' => [],
        'snapshot' => null,
        'cleanup' => ['ok' => null, 'skipped' => true, 'reason' => 'fatal shutdown'],
        'fatal' => $last,
    ]);

    $resultWritten = true;
});

try {
    $app = require __DIR__.'/bootstrap.php';
    StagingGuard::assert($app);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Harness gagal sebelum run dimulai: '.$e->getMessage()."\n");
    exit(3);
}

$exitCodes = [];

for ($iteration = 1; $iteration <= $iterations; $iteration++) {
    $runId = conc_run_id($scenarioName);
    $runDir = rtrim($manifestRoot, '/\\').DIRECTORY_SEPARATOR.$runId;
    $currentRun = ['run_id' => $runId, 'scenario' => $scenarioName, 'order' => $order, 'run_dir' => $runDir];

    try {
        $result = conc_run_iteration(
            scenario: $scenarios[$scenarioName],
            scenarioName: $scenarioName,
            order: $order,
            timeoutMs: $timeoutMs,
            keep: $keep,
            runDir: $runDir,
            runId: $runId,
        );
    } catch (\Throwable $e) {
        $result = conc_fatal_result($runId, $scenarioName, $order, $e, $runDir);
    }

    conc_write_result($runDir, $result);
    conc_print_summary($result);

    $resultWritten = true;
    $currentRun = null;

    $exitCodes[] = match ($result['verdict']['status']) {
        'PASS' => 0,
        'FAIL' => 1,
        default => 2,
    };

    if (($result['fatal'] ?? null) !== null) {
        $exitCodes[count($exitCodes) - 1] = 3;
    }
}

if (in_array(3, $exitCodes, true)) {
    exit(3);
}

if (in_array(1, $exitCodes, true)) {
    exit(1);
}

if (in_array(2, $exitCodes, true)) {
    exit(2);
}

exit(0);

/**
 * @param  array<string, mixed>  $scenario
 * @return array<string, mixed>
 */
function conc_run_iteration(
    array $scenario,
    string $scenarioName,
    string $order,
    int $timeoutMs,
    bool $keep,
    string $runDir,
    string $runId,
): array {
    if (! is_dir($runDir) && ! mkdir($runDir, 0777, true) && ! is_dir($runDir)) {
        throw new RuntimeException("Tidak dapat membuat direktori run: {$runDir}");
    }

    $manifest = new Manifest($runId, $runDir);
    $manifest->setMeta('scenario', $scenarioName);
    $manifest->setMeta('order', $order);
    $manifest->save();

    $gate = null;
    $verdict = null;
    $snapshot = null;
    $overlap = null;
    $waitSeconds = [];
    $cleanup = null;
    $fatal = null;
    $activity = null;
    $diagnostics = [];

    /** @var array<string, array<string, mixed>> $workers */
    $workers = [];

    /** @var array<string, resource> $handles */
    $handles = [];

    /** @var array<string, array<string, mixed>> $processStatus */
    $processStatus = [];

    try {
        $fixture = (new FixtureFactory($manifest, $runId))->build($scenario['fixture']);
        $case = $fixture['case'];
        $plan = $scenario['workers'];

        // The gate must start from a clean connection: fixture writes have to
        // be committed before BEGIN, otherwise the harness is testing its own
        // open transaction instead of the cases row lock.
        $fixtureConnection = DB::connection();
        $diagnostics['fixture_transaction'] = [
            'connection' => $fixtureConnection->getName(),
            'database' => $fixtureConnection->getDatabaseName(),
            'transaction_level' => $fixtureConnection->transactionLevel(),
            'captured_at' => date(DATE_ATOM),
        ];

        if ($diagnostics['fixture_transaction']['transaction_level'] !== 0) {
            throw new RuntimeException(
                'Harness error: fixture meninggalkan transaksi terbuka pada koneksi '
                .$diagnostics['fixture_transaction']['connection']
                .' (level '.$diagnostics['fixture_transaction']['transaction_level'].').'
            );
        }

        $gate = new PostgresGate($runId);
        $gate->holdCaseRow($case->id);

        // A blocked row lock is reported by PostgreSQL as a wait on the
        // holder's transaction id, so record ours while the lock is held.
        $diagnostics['coordinator_xid'] = $gate->coordinatorXid();

        $keys = [
            'a' => conc_gate_key($runId, 'a'),
            'b' => conc_gate_key($runId, 'b'),
        ];

        if ($keys['a'] === $keys['b']) {
            $keys['b']++;
        }

        $gate->acquireAdvisory($keys['a']);
        $gate->acquireAdvisory($keys['b']);

        $spawnOrder = $order === 'ba' ? ['b', 'a'] : ['a', 'b'];

        if ($order === 'simultaneous') {
            foreach ($spawnOrder as $role) {
                $spawn = conc_spawn_worker($role, $plan[$role], $fixture, $case, $runId, $keys[$role], $runDir);
                $handles[$role] = $spawn['handle'];
                $workers[$role] = $spawn['meta'];
            }

            foreach ($spawnOrder as $role) {
                $ready = conc_wait_for_ready($workers[$role], $handles[$role], $timeoutMs);
                $diagnostics['ready'][$role] = $ready;

                if ($ready) {
                    $workers[$role]['ready_data'] = conc_read_ready($workers[$role]);
                }

                // Releasing is harmless when the worker died; it also stops a
                // slow worker from being stranded on the advisory gate.
                $gate->releaseAdvisory($keys[$role]);
            }
        } else {
            $first = $spawnOrder[0];
            $second = $spawnOrder[1];

            $spawn = conc_spawn_worker($first, $plan[$first], $fixture, $case, $runId, $keys[$first], $runDir);
            $handles[$first] = $spawn['handle'];
            $workers[$first] = $spawn['meta'];

            $readyFirst = conc_wait_for_ready($workers[$first], $handles[$first], $timeoutMs);
            $diagnostics['ready'][$first] = $readyFirst;
            $gate->releaseAdvisory($keys[$first]);

            if ($readyFirst) {
                $workers[$first]['ready_data'] = conc_read_ready($workers[$first]);

                $firstWait = $gate->waitForBlockedWorkers(
                    [conc_descriptor($first, $runId, $workers[$first])],
                    $timeoutMs,
                );
                $diagnostics['first_wait'][$first] = $firstWait;

                if (! $firstWait['conclusive']) {
                    // The row lock is still held here. Keep the raw snapshot
                    // before anything is released or terminated.
                    $activity = ($activity ?? []) + ['after_first_wait' => conc_safe_dump($gate)];
                    $diagnostics['pg_locks']['after_first_wait'] = conc_safe_locks(
                        $gate,
                        [conc_descriptor($first, $runId, $workers[$first])],
                    );
                }
            } else {
                $diagnostics['first_wait'][$first] = [
                    'conclusive' => false,
                    'reason' => "ready file {$first} tidak muncul",
                    'phase' => conc_read_phase($workers[$first]['phase_file'] ?? ''),
                ];
            }

            // Worker B must be spawned even when the first gate check failed,
            // so the final check still sees two live processes.
            $spawn = conc_spawn_worker($second, $plan[$second], $fixture, $case, $runId, $keys[$second], $runDir);
            $handles[$second] = $spawn['handle'];
            $workers[$second] = $spawn['meta'];

            $readySecond = conc_wait_for_ready($workers[$second], $handles[$second], $timeoutMs);
            $diagnostics['ready'][$second] = $readySecond;

            if ($readySecond) {
                $workers[$second]['ready_data'] = conc_read_ready($workers[$second]);
            }

            $gate->releaseAdvisory($keys[$second]);
        }

        $descriptors = [];
        foreach ($spawnOrder as $role) {
            $descriptors[$role] = conc_descriptor($role, $runId, $workers[$role]);
        }

        $overlap = $gate->waitForBlockedWorkers(array_values($descriptors), $timeoutMs);

        // Both workers must have been spawned for the manifest case; a
        // mismatch means the lock proof cannot describe one case.
        $diagnostics['case_target'] = conc_case_target($case, $workers);

        if (! $diagnostics['case_target']['same_case']) {
            $overlap['conclusive'] = false;
            $overlap['reason'] = 'worker tidak memakai case/public_ref yang sama dengan manifest';
        }

        $diagnostics['final_wait'] = $overlap;

        if (! $overlap['conclusive']) {
            // Raw, unfiltered activity is captured while the coordinator still
            // owns the row lock, so blockers and queries are visible.
            $activity = ($activity ?? []) + ['final_gate' => conc_safe_dump($gate)];
            $diagnostics['pg_locks']['final_gate'] = conc_safe_locks($gate, array_values($descriptors));

            $verdict = [
                'status' => 'INCONCLUSIVE',
                'checks' => [[
                    'name' => 'kedua worker terdeteksi menunggu row lock secara bersamaan',
                    'ok' => false,
                    'actual' => [
                        'overlap' => $overlap,
                        'activity' => $activity,
                    ],
                ]],
            ];
        } else {
            $waitSeconds = $gate->waitDurations(array_values($descriptors));
            $gate->releaseCaseRow();

            foreach ($spawnOrder as $role) {
                if (! isset($handles[$role], $workers[$role])) {
                    continue;
                }

                $workers[$role]['process_result'] = conc_wait_for_exit($workers[$role], $handles[$role], $timeoutMs);
                $workers[$role]['result'] = conc_read_result($workers[$role]['result_file']);
            }

            $snapshot = Assertions::snapshot($case->id);

            $missing = [];
            $forAssertions = [];

            foreach ($plan as $role => $definition) {
                $workerResult = $workers[$role]['result'] ?? null;

                if (! is_array($workerResult) || ! isset($workerResult['http']['status'])) {
                    $missing[] = $role;
                }

                $forAssertions[$role] = [
                    'action' => $definition['action'],
                    'result' => is_array($workerResult) ? $workerResult : [],
                ];
            }

            $verdict = $missing === []
                ? Assertions::evaluate($scenarioName, $forAssertions, $snapshot)
                : [
                    'status' => 'INCONCLUSIVE',
                    'checks' => [[
                        'name' => 'respons HTTP kedua worker tersedia',
                        'ok' => false,
                        'actual' => $missing,
                    ]],
                ];
        }
    } catch (\Throwable $e) {
        $fatal = [
            'class' => $e::class,
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ];

        $diagnostics['fatal'] = $fatal;

        if ($gate !== null && $gate->rowLockHeld()) {
            $activity = ($activity ?? []) + ['fatal' => conc_safe_dump($gate)];
        }

        if ($verdict === null) {
            $verdict = [
                'status' => 'INCONCLUSIVE',
                'checks' => [[
                    'name' => 'harness menyelesaikan skenario',
                    'ok' => false,
                    'actual' => $fatal,
                ]],
            ];
        }
    } finally {
        if ($gate !== null && $gate->rowLockHeld()) {
            $gate->rollbackCaseRow();
        }

        // Capture process state before anything is terminated: an absent
        // pg_stat_activity row plus a still-running OS process is a diagnostic,
        // not proof of where the worker stopped.
        $statusActivity = $activity['final_gate'] ?? $activity['after_first_wait'] ?? [];

        foreach ($workers as $role => $worker) {
            $processStatus[$role] = conc_process_status($role, $worker, $handles[$role] ?? null, $statusActivity);
        }

        foreach ($handles as $process) {
            conc_terminate_if_running($process);
        }

        foreach ($workers as $role => $worker) {
            if (! array_key_exists('result', $workers[$role])) {
                $workers[$role]['result'] = conc_read_result($worker['result_file']);
            }

            $workers[$role]['phase_log'] = conc_read_phase($worker['phase_file'] ?? '');
        }

        if ($keep) {
            $cleanup = ['ok' => null, 'skipped' => true];
        } else {
            try {
                $cleanup = (new Cleanup($manifest))->run();
            } catch (\Throwable $cleanupError) {
                $cleanup = [
                    'ok' => false,
                    'error' => [
                        'class' => $cleanupError::class,
                        'message' => $cleanupError->getMessage(),
                        'file' => $cleanupError->getFile(),
                        'line' => $cleanupError->getLine(),
                    ],
                ];
            }
        }
    }

    return [
        'run_id' => $runId,
        'scenario' => $scenarioName,
        'order' => $order,
        'generated_at' => date(DATE_ATOM),
        'verdict' => $verdict,
        'overlap' => $overlap,
        'wait_seconds' => $waitSeconds,
        'workers' => $workers,
        'snapshot' => $snapshot,
        'cleanup' => $cleanup,
        'process_status' => $processStatus,
        'fatal' => $fatal,
        'exception' => $fatal,
        'diagnostic' => $fatal ?? ($diagnostics['final_wait'] ?? null),
        'activity' => $activity,
        'diagnostics' => $diagnostics,
        'manifest' => $manifest->path(),
    ];
}

/**
 * @param  array<string, mixed>  $definition
 * @param  array{case: \App\Models\LegalCase, actors: array<string, \App\Models\User>}  $fixture
 * @return array{handle: resource, meta: array<string, mixed>}
 */
function conc_spawn_worker(
    string $role,
    array $definition,
    array $fixture,
    \App\Models\LegalCase $case,
    string $runId,
    int $gateKey,
    string $runDir,
): array {
    $actor = $fixture['actors'][$definition['actor']] ?? null;

    if ($actor === null) {
        throw new RuntimeException("Actor fixture tidak ditemukan: {$definition['actor']}");
    }

    $readyFile = $runDir.DIRECTORY_SEPARATOR."worker-{$role}.ready.json";
    $resultFile = $runDir.DIRECTORY_SEPARATOR."worker-{$role}.result.json";
    $stdoutFile = $runDir.DIRECTORY_SEPARATOR."worker-{$role}.stdout.log";
    $stderrFile = $runDir.DIRECTORY_SEPARATOR."worker-{$role}.stderr.log";
    $phaseFile = $runDir.DIRECTORY_SEPARATOR."worker-{$role}.phase.log";

    $command = [
        PHP_BINARY,
        __DIR__.'/worker.php',
        '--run-id='.$runId,
        '--role='.$role,
        '--action='.$definition['action'],
        '--actor-id='.$actor->id,
        '--case-id='.$case->id,
        '--public-ref='.$case->public_ref,
        '--gate-key='.$gateKey,
        '--ready-file='.$readyFile,
        '--result-file='.$resultFile,
        '--phase-file='.$phaseFile,
    ];

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $stdoutFile, 'a'],
        2 => ['file', $stderrFile, 'a'],
    ];

    $process = proc_open(
        $command,
        $descriptors,
        $pipes,
        dirname(__DIR__, 2),
        null,
        ['bypass_shell' => true],
    );

    if (! is_resource($process)) {
        throw new RuntimeException("Gagal menjalankan worker {$role}.");
    }

    fclose($pipes[0]);

    return [
        'handle' => $process,
        'meta' => [
            'plan' => $definition,
            'actor_id' => $actor->id,
            'ready' => $readyFile,
            'result_file' => $resultFile,
            'stdout' => $stdoutFile,
            'stderr' => $stderrFile,
            'phase_file' => $phaseFile,
            'application_name' => PostgresGate::applicationName($runId, 'worker_'.$role),
            'case_id' => (int) $case->id,
            'public_ref' => (string) $case->public_ref,
        ],
    ];
}

/**
 * @param  array<string, mixed>  $worker
 * @param  resource  $process
 */
function conc_wait_for_ready(array $worker, $process, int $timeoutMs): bool
{
    $deadline = microtime(true) + ($timeoutMs / 1000);

    while (microtime(true) < $deadline) {
        clearstatcache(true, $worker['ready']);

        if (is_file($worker['ready'])) {
            return true;
        }

        $status = proc_get_status($process);

        if (! $status['running']) {
            return false;
        }

        usleep(20_000);
    }

    return false;
}

/**
 * @param  array<string, mixed>  $worker
 * @param  resource  $process
 * @return array{exit_code: int|null, timed_out: bool}
 */
function conc_wait_for_exit(array $worker, $process, int $timeoutMs): array
{
    $deadline = microtime(true) + ($timeoutMs / 1000);
    $status = proc_get_status($process);

    while ($status['running'] && microtime(true) < $deadline) {
        usleep(20_000);
        $status = proc_get_status($process);
    }

    if ($status['running']) {
        conc_terminate_if_running($process);

        return ['exit_code' => null, 'timed_out' => true];
    }

    $exitCode = $status['exitcode'];
    proc_close($process);

    return ['exit_code' => $exitCode, 'timed_out' => false];
}

/**
 * @param  resource|null  $process
 */
function conc_terminate_if_running($process): void
{
    if (! is_resource($process)) {
        return;
    }

    $status = proc_get_status($process);

    if ($status['running']) {
        proc_terminate($process);

        $deadline = microtime(true) + 5;

        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);

            if (! $status['running']) {
                break;
            }

            usleep(50_000);
        }
    }

    @proc_close($process);
}

/**
 * Snapshot of the OS process and its last phase. Never serialises the resource.
 *
 * @param  array<string, mixed>  $worker
 * @param  resource|null  $process
 * @param  array<int, array<string, mixed>>  $activityRows
 * @return array<string, mixed>
 */
function conc_process_status(string $role, array $worker, $process, array $activityRows): array
{
    $status = is_resource($process) ? proc_get_status($process) : null;
    $ready = $worker['ready_data'] ?? null;
    $dbPid = is_array($ready) && isset($ready['db_pid']) ? (int) $ready['db_pid'] : null;
    $applicationName = (string) ($worker['application_name'] ?? '');

    $seenInActivity = false;

    foreach ($activityRows as $row) {
        if ($dbPid !== null && (int) ($row['pid'] ?? 0) === $dbPid) {
            $seenInActivity = true;
            break;
        }

        if ($applicationName !== '' && (string) ($row['application_name'] ?? '') === $applicationName) {
            $seenInActivity = true;
            break;
        }
    }

    $running = $status !== null && ($status['running'] ?? false) === true;

    return [
        'role' => $role,
        'pid' => $status !== null ? (int) $status['pid'] : ($ready['pid'] ?? null),
        'db_pid' => $dbPid,
        'ready_at' => is_array($ready) ? ($ready['ready_at'] ?? null) : null,
        'application_name' => $applicationName,
        'captured_at' => date(DATE_ATOM),
        'running' => $running,
        'exitcode' => $status['exitcode'] ?? ($worker['process_result']['exit_code'] ?? null),
        'signaled' => $status['signaled'] ?? null,
        'termsig' => $status['termsig'] ?? null,
        'stopped' => $status['stopped'] ?? null,
        'last_phase' => conc_last_phase((string) ($worker['phase_file'] ?? '')),
        'seen_in_pg_stat_activity' => $seenInActivity,
        'diagnostic' => $running && ! $seenInActivity
            ? 'proses masih berjalan tetapi tidak punya sesi di pg_stat_activity; kemungkinan hang di luar database, belum terbukti'
            : null,
    ];
}

/**
 * Last phase breadcrumb written by a worker, or null when it wrote none.
 */
function conc_last_phase(string $path): ?string
{
    $lines = conc_read_phase($path);
    $last = end($lines);

    if ($last === false) {
        return null;
    }

    $decoded = json_decode($last, true);

    return is_array($decoded) ? (string) ($decoded['phase'] ?? '') : $last;
}

/**
 * @return array<string, mixed>|null
 */
function conc_read_result(string $path): ?array
{
    if (! is_file($path)) {
        return null;
    }

    $raw = file_get_contents($path);
    $decoded = json_decode($raw === false ? '' : $raw, true);

    return is_array($decoded) ? $decoded : null;
}

/**
 * @param  array<string, mixed>  $worker
 * @return array<string, mixed>|null
 */
function conc_read_ready(array $worker): ?array
{
    $ready = conc_read_result($worker['ready'] ?? '');

    return $ready === null ? null : $ready;
}

/**
 * @return array<int, string>
 */
function conc_read_phase(string $path): array
{
    if ($path === '' || ! is_file($path)) {
        return [];
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

    return $lines === false ? [] : array_values($lines);
}

/**
 * Which case each worker was spawned for, compared to the manifest case.
 *
 * @param  array<string, array<string, mixed>>  $workers
 * @return array{case_id: int, public_ref: string, workers: array<string, array<string, mixed>>, same_case: bool}
 */
function conc_case_target(\App\Models\LegalCase $case, array $workers): array
{
    $entries = [];
    $same = $workers !== [];

    foreach ($workers as $role => $worker) {
        $caseId = isset($worker['case_id']) ? (int) $worker['case_id'] : null;
        $publicRef = isset($worker['public_ref']) ? (string) $worker['public_ref'] : null;
        $matches = $caseId === (int) $case->id && $publicRef === (string) $case->public_ref;
        $same = $same && $matches;

        $entries[(string) $role] = [
            'case_id' => $caseId,
            'public_ref' => $publicRef,
            'matches_manifest' => $matches,
        ];
    }

    return [
        'case_id' => (int) $case->id,
        'public_ref' => (string) $case->public_ref,
        'workers' => $entries,
        'same_case' => $same,
    ];
}

/**
 * @param  array<string, mixed>  $worker
 * @return array{role: string, db_pid: int|null, application_name: string}
 */
function conc_descriptor(string $role, string $runId, array $worker): array
{
    $ready = $worker['ready_data'] ?? null;

    return [
        'role' => $role,
        'db_pid' => is_array($ready) && isset($ready['db_pid']) ? (int) $ready['db_pid'] : null,
        'application_name' => $worker['application_name'] ?? PostgresGate::applicationName($runId, 'worker_'.$role),
    ];
}

/**
 * @return array<string, mixed>
 */
function conc_fatal_result(string $runId, string $scenarioName, string $order, \Throwable $e, string $runDir): array
{
    return [
        'run_id' => $runId,
        'scenario' => $scenarioName,
        'order' => $order,
        'generated_at' => date(DATE_ATOM),
        'verdict' => [
            'status' => 'INCONCLUSIVE',
            'checks' => [[
                'name' => 'harness menyelesaikan skenario',
                'ok' => false,
                'actual' => [
                    'class' => $e::class,
                    'message' => $e->getMessage(),
                ],
            ]],
        ],
        'exception' => [
            'class' => $e::class,
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ],
        'diagnostic' => $e->getMessage(),
        'workers' => [],
        'overlap' => null,
        'wait_seconds' => [],
        'snapshot' => null,
        'process_status' => [],
        'cleanup' => ['ok' => null, 'skipped' => true, 'reason' => 'fatal'],        'fatal' => [
            'class' => $e::class,
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ],
        'manifest' => $runDir.DIRECTORY_SEPARATOR.'manifest.json',
    ];
}

function conc_gate_key(string $runId, string $role): int
{
    return abs(crc32($runId.'|'.$role));
}

function conc_run_id(string $scenario): string
{
    return 'conc-'.date('Ymd-His').'-'.substr(bin2hex(random_bytes(4)), 0, 8);
}

/**
 * @return array<int, array<string, mixed>>
 */
function conc_safe_dump(?PostgresGate $gate): array
{
    if ($gate === null) {
        return [];
    }

    try {
        return $gate->dumpActivity();
    } catch (\Throwable $e) {
        return [[
            'error' => 'dumpActivity gagal',
            'class' => $e::class,
            'message' => $e->getMessage(),
        ]];
    }
}

/**
 * @param  array<int, array<string, mixed>>  $workers
 * @return array<int, array<string, mixed>>
 */
function conc_safe_locks(?PostgresGate $gate, array $workers): array
{
    if ($gate === null) {
        return [];
    }

    try {
        return $gate->lockRows($workers);
    } catch (\Throwable $e) {
        return [[
            'error' => 'lockRows gagal',
            'class' => $e::class,
            'message' => $e->getMessage(),
        ]];
    }
}

/**
 * @param  array<string, mixed>  $result
 */
function conc_write_result(string $runDir, array $result): void
{
    if (! is_dir($runDir) && ! mkdir($runDir, 0777, true) && ! is_dir($runDir)) {
        fwrite(STDERR, "Gagal membuat direktori result: {$runDir}\n");

        return;
    }

    $encoded = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

    if ($encoded === false) {
        // Keep the fallback to scalar values only: the original payload is
        // what failed to encode, so reusing it could fail again.
        $encoded = json_encode([
            'run_id' => $result['run_id'] ?? null,
            'scenario' => $result['scenario'] ?? null,
            'order' => $result['order'] ?? null,
            'generated_at' => date(DATE_ATOM),
            'verdict' => [
                'status' => 'INCONCLUSIVE',
                'checks' => [[
                    'name' => 'result.json dapat diserialisasi',
                    'ok' => false,
                    'actual' => 'json_encode gagal',
                ]],
            ],
            'json_error' => json_last_error_msg(),
            'diagnostic' => 'result.json tidak dapat diserialisasi; lihat stdout/stderr dan phase log.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if ($encoded === false) {
            $encoded = '{"json_error":"'.addslashes(json_last_error_msg()).'"}';
        }
    }

    if (file_put_contents($runDir.DIRECTORY_SEPARATOR.'result.json', $encoded) === false) {
        fwrite(STDERR, "Gagal menulis result.json di {$runDir}\n");
    }
}

/**
 * @param  array<string, mixed>  $result
 */
function conc_print_summary(array $result): void
{
    printf(
        "[%s] %s order=%s run=%s\n",
        $result['verdict']['status'],
        $result['scenario'],
        $result['order'],
        $result['run_id'],
    );

    foreach ($result['verdict']['checks'] as $check) {
        printf("  %s %s\n", $check['ok'] ? 'OK   ' : 'GAGAL', $check['name']);
    }

    if (($result['cleanup']['ok'] ?? null) === false) {
        printf("  GAGAL cleanup tidak lengkap, lihat %s\n", $result['manifest'] ?? 'manifest');
    }
}

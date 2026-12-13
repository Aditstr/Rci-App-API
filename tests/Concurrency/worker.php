<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concurrency\Support\Cli;
use Tests\Concurrency\Support\PostgresGate;
use Tests\Concurrency\Support\StagingGuard;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';
require_once __DIR__.'/Support/Cli.php';

/*
|--------------------------------------------------------------------------
| Worker process
|--------------------------------------------------------------------------
|
| Boots its own Laravel instance, waits on the advisory gate, then dispatches
| one real HTTP request through the HTTP kernel. The coordinator holds the
| cases row lock, so the request blocks on the same row as its peer.
|
| Every step is appended to worker-<role>.phase.log before it runs, so the
| last surviving line still shows where a killed worker stopped.
|
*/

$options = Cli::options($argv);

$resultFile = $options['result-file'] ?? null;
$phaseFile = $options['phase-file'] ?? null;

$phase = static function (string $name, array $context = []) use ($phaseFile): void {
    if ($phaseFile === null || $phaseFile === '') {
        return;
    }

    $line = json_encode([
        'at' => date(DATE_ATOM),
        'phase' => $name,
        'context' => $context,
    ], JSON_UNESCAPED_SLASHES);

    if ($line === false) {
        $line = date(DATE_ATOM).' '.$name;
    }

    @file_put_contents($phaseFile, $line."\n", FILE_APPEND | LOCK_EX);
};

$phase('bootstrap');

register_shutdown_function(static function () use ($phase): void {
    $last = error_get_last();
    $fatalTypes = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
    $fatal = $last !== null && (($last['type'] ?? 0) & $fatalTypes) !== 0;

    $phase('shutdown', $fatal ? [
        'fatal' => true,
        'type' => $last['type'] ?? null,
        'message' => $last['message'] ?? null,
        'file' => $last['file'] ?? null,
        'line' => $last['line'] ?? null,
    ] : ['fatal' => false]);
});

$result = [
    'run_id' => $options['run-id'] ?? null,
    'role' => $options['role'] ?? null,
    'action' => $options['action'] ?? null,
    'actor_id' => isset($options['actor-id']) ? (int) $options['actor-id'] : null,
    'case_id' => isset($options['case-id']) ? (int) $options['case-id'] : null,
    'public_ref' => $options['public-ref'] ?? null,
    'application_name' => null,
    'db_pid' => null,
    'http' => null,
    'duration_ms' => null,
    'error' => null,
];

$exitCode = 0;

try {
    $required = Cli::requireOptions($options, [
        'run-id',
        'role',
        'action',
        'actor-id',
        'case-id',
        'public-ref',
        'gate-key',
        'ready-file',
        'result-file',
        'phase-file',
    ]);

    $phase('guard');

    $app = require __DIR__.'/bootstrap.php';

    StagingGuard::assert($app);

    $phase('database_connection');

    $applicationName = PostgresGate::applicationName($required['run-id'], 'worker_'.$required['role']);
    $result['application_name'] = $applicationName;

    DB::select("select set_config('application_name', ?, false)", [$applicationName]);
    $result['db_pid'] = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;

    $phase('application_name_set', [
        'application_name' => $applicationName,
        'db_pid' => $result['db_pid'],
    ]);

    file_put_contents($required['ready-file'], json_encode([
        'pid' => getmypid(),
        'db_pid' => $result['db_pid'],
        'application_name' => $applicationName,
        'ready_at' => microtime(true),
    ], JSON_PRETTY_PRINT));

    $phase('ready', ['ready_at' => microtime(true)]);

    $phase('advisory_wait', ['gate_key' => (int) $required['gate-key']]);
    DB::select('select pg_advisory_lock_shared(?)', [(int) $required['gate-key']]);
    $phase('advisory_acquired', ['gate_key' => (int) $required['gate-key']]);
    DB::select('select pg_advisory_unlock_shared(?)', [(int) $required['gate-key']]);

    $user = \App\Models\User::query()->findOrFail((int) $required['actor-id']);
    Sanctum::actingAs($user, ['*']);

    $action = $required['action'];
    $caseId = (int) $required['case-id'];
    $publicRef = $required['public-ref'];

    $uri = match ($action) {
        'accept' => "/api/v1/paralegal/consultations/queue/{$publicRef}/accept",
        'release' => "/api/v1/paralegal/consultations/{$publicRef}/release",
        'complete' => "/api/v1/paralegal/consultations/{$publicRef}/complete",
        'cancel' => "/api/v1/rci/consultations/{$publicRef}/cancel",
        'chat' => "/api/v1/cases/{$caseId}/messages",
        default => throw new RuntimeException("Action tidak dikenal: {$action}"),
    };

    $payload = match ($action) {
        'release' => ['reason' => 'unavailable'],
        'chat' => ['message' => 'Pesan uji concurrency.'],
        default => [],
    };

    $server = [
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
        'REMOTE_ADDR' => '127.0.0.1',
    ];

    $request = Request::create(
        $uri,
        'POST',
        [],
        [],
        [],
        $server,
        $payload === [] ? null : json_encode($payload),
    );

    $kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);

    $phase('request_start', ['action' => $action, 'uri' => $uri]);

    $startedAt = microtime(true);
    $response = $kernel->handle($request);
    $result['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
    $kernel->terminate($request, $response);

    $content = $response->getContent();
    $decoded = json_decode($content === false ? '' : $content, true);

    $result['http'] = [
        'status' => $response->getStatusCode(),
        'body' => is_array($decoded) ? $decoded : $content,
    ];

    $phase('request_complete', [
        'status' => $response->getStatusCode(),
        'duration_ms' => $result['duration_ms'],
    ]);
} catch (\Throwable $e) {
    $result['error'] = [
        'class' => $e::class,
        'message' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ];
    $phase('error', $result['error']);
    $exitCode = 1;
}

if ($resultFile !== null) {
    $encoded = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

    if ($encoded === false) {
        $encoded = json_encode([
            'run_id' => $result['run_id'],
            'role' => $result['role'],
            'action' => $result['action'],
            'error' => $result['error'],
            'json_error' => json_last_error_msg(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if ($encoded === false) {
            $encoded = '{"json_error":"'.addslashes(json_last_error_msg()).'"}';
        }
    }

    file_put_contents($resultFile, $encoded);
    $phase('result_written', [
        'result_file' => $resultFile,
        'written' => is_file($resultFile),
    ]);
}

exit($exitCode);

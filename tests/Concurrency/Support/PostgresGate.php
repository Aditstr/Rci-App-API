<?php

declare(strict_types=1);

namespace Tests\Concurrency\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Coordinator-side gate.
 *
 * Two mechanisms are combined:
 *  1. Session advisory locks stop every worker before it sends its request.
 *  2. Row lock on cases forces both workers to queue on the same row.
 *
 * pg_stat_activity and pg_blocking_pids() are the proof that both workers
 * were queued behind this coordinator at the same time. A wait only counts
 * when the blocking query is a locking statement against cases and its
 * blocker chain reaches the coordinator; every other wait (users, advisory,
 * FK, unrelated transactionid) is kept as discarded evidence so it can never
 * pass as a cases row lock.
 */
final class PostgresGate
{
    private ConnectionInterface $connection;

    private ?int $pid = null;

    private ?string $coordinatorXid = null;

    private bool $rowLocked = false;

    public function __construct(private readonly string $runId)
    {
        $this->connection = DB::connection();

        $this->connection->select(
            "select set_config('application_name', ?, false)",
            [self::applicationName($runId, 'gate')],
        );
    }

    public static function applicationName(string $runId, string $role): string
    {
        return 'rci_conc_'.self::slug($runId).'_'.$role;
    }

    public function pid(): ?int
    {
        return $this->pid;
    }

    /**
     * XID of the transaction holding the cases row lock, or null when
     * PostgreSQL has not assigned one (no proof is fabricated).
     */
    public function coordinatorXid(): ?string
    {
        return $this->coordinatorXid;
    }

    public function acquireAdvisory(int $key): void
    {
        $this->connection->select('select pg_advisory_lock(?)', [$key]);
    }

    public function releaseAdvisory(int $key): void
    {
        $this->connection->select('select pg_advisory_unlock(?)', [$key]);
    }

    public function holdCaseRow(int $caseId): void
    {
        $this->connection->beginTransaction();

        // The PID must describe the live transaction that holds the row lock,
        // so it is read after BEGIN on the same connection.
        $this->pid = (int) $this->connection->selectOne('select pg_backend_pid() as pid')->pid;

        $locked = $this->connection->selectOne(
            'select id from cases where id = ? for update',
            [$caseId],
        );

        if ($locked === null) {
            $this->connection->rollBack();
            $this->pid = null;

            throw new RuntimeException("Case fixture tidak ditemukan saat mengunci baris: {$caseId}");
        }

        $this->rowLocked = true;

        // A waiter is reported in pg_locks as an ungranted lock on the
        // holder's XID, so record our own XID while the row lock is held.
        $xid = $this->connection->selectOne('select pg_current_xact_id_if_assigned()::text as xid');
        $this->coordinatorXid = isset($xid->xid) ? (string) $xid->xid : null;
    }

    public function releaseCaseRow(): void
    {
        if (! $this->rowLocked) {
            return;
        }

        $this->connection->commit();
        $this->rowLocked = false;
    }

    public function rollbackCaseRow(): void
    {
        if (! $this->rowLocked) {
            return;
        }

        $this->connection->rollBack();
        $this->rowLocked = false;
    }

    public function rowLockHeld(): bool
    {
        return $this->rowLocked;
    }

    /**
     * Raw, unfiltered snapshot of every session in the current database.
     * Call this while the row lock is still held so the blocker PID and the
     * blocked worker queries are visible exactly as PostgreSQL saw them.
     *
     * @return array<int, array<string, mixed>>
     */
    public function dumpActivity(): array
    {
        $this->clearStatsSnapshot();

        $rows = $this->connection->select(
            "SELECT pid,
                    application_name,
                    usename,
                    state,
                    wait_event_type,
                    wait_event,
                    backend_xid::text AS backend_xid,
                    xact_start,
                    query_start,
                    state_change,
                    query,
                    pg_blocking_pids(pid) AS blockers
             FROM pg_stat_activity
             WHERE datname = current_database()
             ORDER BY pid",
        );

        return array_map(static fn (object $row): array => [
            'pid' => (int) $row->pid,
            'application_name' => (string) ($row->application_name ?? ''),
            'usename' => (string) ($row->usename ?? ''),
            'state' => $row->state,
            'wait_event_type' => $row->wait_event_type,
            'wait_event' => $row->wait_event,
            'backend_xid' => $row->backend_xid !== null ? (string) $row->backend_xid : null,
            'xact_start' => $row->xact_start,
            'query_start' => $row->query_start,
            'state_change' => $row->state_change,
            'query' => (string) $row->query,
            'blockers' => (string) ($row->blockers ?? ''),
        ], $rows);
    }

    /**
     * Raw pg_locks rows for this coordinator and every known worker.
     *
     * A blocked FOR UPDATE waits on an ungranted transactionid lock. The
     * row lock itself normally lives in the tuple on disk and is not shown
     * as a granted tuple lock, so no tuple lock is required here.
     *
     * @param  array<int, array<string, mixed>>  $workers
     * @return array<int, array<string, mixed>>
     */
    public function lockRows(array $workers): array
    {
        $pids = [];

        if ($this->pid !== null) {
            $pids[] = $this->pid;
        }

        foreach (self::normaliseWorkers($workers) as $worker) {
            if ($worker['db_pid'] !== null) {
                $pids[] = $worker['db_pid'];
            }
        }

        $pids = array_values(array_unique($pids));

        if ($pids === []) {
            return [];
        }

        $rows = $this->connection->select(
            'select l.pid,
                    l.locktype,
                    l.mode,
                    l.granted,
                    l.transactionid::text as transactionid,
                    l.relation as relation_oid,
                    c.relname as relation_name,
                    n.nspname as relation_schema,
                    l.page,
                    l.tuple
             from pg_locks l
             left join pg_class c on c.oid = l.relation
             left join pg_namespace n on n.oid = c.relnamespace
             where l.pid in ('.implode(', ', array_fill(0, count($pids), '?')).')
             order by l.pid, l.granted, l.locktype',
            $pids,
        );

        return array_map(static fn (object $row): array => [
            'pid' => (int) $row->pid,
            'locktype' => (string) $row->locktype,
            'mode' => (string) $row->mode,
            'granted' => $row->granted === true || $row->granted === 't' || $row->granted === 1,
            'transactionid' => $row->transactionid !== null ? (string) $row->transactionid : null,
            'relation_oid' => $row->relation_oid !== null ? (int) $row->relation_oid : null,
            'relation_name' => $row->relation_name !== null ? (string) $row->relation_name : null,
            'relation_schema' => $row->relation_schema !== null ? (string) $row->relation_schema : null,
            'page' => $row->page !== null ? (int) $row->page : null,
            'tuple' => $row->tuple !== null ? (int) $row->tuple : null,
        ], $rows);
    }

    /**
     * Poll until every worker waits behind this coordinator, directly or via
     * another worker of the same run.
     *
     * Each worker descriptor is ['role' => 'a', 'db_pid' => int|null,
     * 'application_name' => string]. A row only counts when it matches the
     * worker identity, the wait is a locking query against cases, and its
     * pg_blocking_pids() chain reaches the coordinator through run-owned
     * workers only. The same-poll pg_locks snapshot must show one cases row.
     * Any other wait is recorded in discarded_evidence.
     *
     * @param  array<int, array<string, mixed>>  $workers
     * @return array{conclusive: bool, evidence: array<string, array<string, mixed>>, discarded_evidence: array<int, array<string, mixed>>, pg_locks: array<int, array<string, mixed>>, elapsed_ms: int, missing: array<int, string>, coordinator_pid: int|null, blocker_chains?: array<string, array<int, int>>, lock_target?: string|null, reason?: string}
     */
    public function waitForBlockedWorkers(array $workers, int $timeoutMs): array
    {
        $startedAt = microtime(true);
        $deadline = $startedAt + ($timeoutMs / 1000);
        $expected = self::normaliseWorkers($workers);
        $workerPids = self::workerPids($expected);
        $firstSeen = [];
        $evidence = [];
        $discarded = [];
        $lastLocks = [];

        if ($expected === []) {
            return [
                'conclusive' => false,
                'evidence' => [],
                'discarded_evidence' => [],
                'pg_locks' => [],
                'elapsed_ms' => 0,
                'missing' => [],
                'coordinator_pid' => $this->pid,
                'reason' => 'tidak ada worker yang diperiksa',
            ];
        }

        while (true) {
            $rows = $this->activityRowsFor($workers);
            $blockersByPid = [];

            foreach ($rows as $row) {
                $blockersByPid[(int) $row->pid] = self::parsePids((string) ($row->blockers ?? ''));
            }

            $candidates = [];
            $paths = [];

            foreach ($rows as $row) {
                $role = $this->matchWorker($row, $expected);
                $reason = $this->rejectionReason($row, $role);

                if ($reason === null) {
                    // A wait on cases is valid when its blocker chain reaches
                    // the coordinator; only run-owned workers may sit between.
                    $path = $this->resolveBlockerPath(
                        (int) $row->pid,
                        $blockersByPid,
                        $workerPids,
                        $this->pid,
                    );

                    if ($path !== []) {
                        $candidates[(string) $role] = $row;
                        $paths[(string) $role] = $path;
                        continue;
                    }

                    $reason = 'blocker chain tidak mencapai coordinator lewat worker run ini';
                }

                if ($this->belongsToRun((string) ($row->application_name ?? ''))
                    || $this->matchesKnownPid($row, $expected)) {
                    $discarded[] = $this->discardedEntry($role, $row, $reason, $paths[(string) $role] ?? null);
                }
            }

            // A hop between two workers is only valid when that worker is
            // itself proven waiting on cases behind the coordinator.
            $candidatePids = array_map(static fn (object $r): int => (int) $r->pid, $candidates);

            foreach ($paths as $role => $path) {
                foreach (array_slice($path, 1, -1) as $hop) {
                    if (in_array($hop, $candidatePids, true)) {
                        continue;
                    }

                    $discarded[] = $this->discardedEntry(
                        (string) $role,
                        $candidates[$role],
                        'worker perantara pada blocker chain tidak terbukti menunggu',
                        $path,
                    );
                    unset($candidates[$role], $paths[$role]);
                    break;
                }
            }

            $targets = [];
            $lastLocks = [];
            $verification = null;

            // Both workers must pass in the same poll, and the lock they wait
            // on must be the same cases row, not just two similar queries.
            if (count($candidates) === count($expected)) {
                $lastLocks = $this->lockRows($workers);
                $verification = $this->verifyLockTargets($candidates, $paths, $lastLocks);
                $targets = $verification['targets'];

                if (! $verification['verified']) {
                    foreach ($candidates as $role => $row) {
                        $discarded[] = $this->discardedEntry(
                            $role,
                            $row,
                            (string) $verification['reason'],
                            $paths[$role] ?? null,
                            $targets[$role] ?? null,
                        );
                    }
                }
            }

            foreach ($candidates as $role => $row) {
                $firstSeen[$role] ??= microtime(true);
                $evidence[$role] = $this->evidenceEntry(
                    $role,
                    $row,
                    $paths[$role],
                    $targets[$role] ?? null,
                    $firstSeen[$role],
                );
            }

            if (($verification['verified'] ?? false) === true) {
                return [
                    'conclusive' => true,
                    'evidence' => $evidence,
                    'discarded_evidence' => self::collapseDiscarded($discarded),
                    'pg_locks' => $lastLocks,
                    'lock_target' => $verification['case_target'] ?? null,
                    'blocker_chains' => $paths,
                    'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                    'missing' => [],
                    'coordinator_pid' => $this->pid,
                ];
            }

            if (microtime(true) >= $deadline) {
                break;
            }

            usleep(50_000);
        }

        return [
            'conclusive' => false,
            'evidence' => $evidence,
            'discarded_evidence' => self::collapseDiscarded($discarded),
            'pg_locks' => $lastLocks,
            'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'missing' => array_values(array_diff(array_keys($expected), array_keys($evidence))),
            'coordinator_pid' => $this->pid,
        ];
    }

    /**
     * Wait duration per worker, measured by PostgreSQL while the row lock is
     * still held. Call this immediately before releaseCaseRow(). Only waits
     * that pass the same cases row-lock test are reported.
     *
     * @param  array<int, array<string, mixed>>  $workers
     * @return array<string, float>
     */
    public function waitDurations(array $workers): array
    {
        $expected = self::normaliseWorkers($workers);
        $workerPids = self::workerPids($expected);
        $rows = $this->activityRowsFor($workers);
        $blockersByPid = [];
        $durations = [];

        foreach ($rows as $row) {
            $blockersByPid[(int) $row->pid] = self::parsePids((string) ($row->blockers ?? ''));
        }

        foreach ($rows as $row) {
            $role = $this->matchWorker($row, $expected);

            if ($role === null || $this->rejectionReason($row, $role) !== null) {
                continue;
            }

            if ($this->resolveBlockerPath((int) $row->pid, $blockersByPid, $workerPids, $this->pid) === []) {
                continue;
            }

            $durations[$role] = round(
                max(0.0, (float) $row->wait_seconds),
                3,
            );
        }

        return $durations;
    }

    /**
     * Follow pg_blocking_pids() from a worker up to the coordinator. Only
     * PIDs of workers in this run may be intermediate hops, so an unrelated
     * session can never legitimise the chain. Returns [] when no path exists.
     *
     * @param  array<int, array<int, int>>  $blockersByPid
     * @param  array<int, int>  $workerPids
     * @return array<int, int>
     */
    private function resolveBlockerPath(int $pid, array $blockersByPid, array $workerPids, ?int $coordinatorPid): array
    {
        if ($coordinatorPid === null) {
            return [];
        }

        $queue = [[$pid]];
        $visited = [$pid => true];

        while ($queue !== []) {
            $path = array_shift($queue);
            $current = $path[count($path) - 1];

            foreach ($blockersByPid[$current] ?? [] as $blocker) {
                if ($blocker === $coordinatorPid) {
                    return array_merge($path, [$blocker]);
                }

                if (isset($visited[$blocker]) || ! in_array($blocker, $workerPids, true)) {
                    continue;
                }

                $visited[$blocker] = true;
                $queue[] = array_merge($path, [$blocker]);
            }
        }

        return [];
    }

    /**
     * @param  array<string, array{role: string, db_pid: int|null, application_name: string}>  $expected
     * @return array<int, int>
     */
    private static function workerPids(array $expected): array
    {
        $pids = [];

        foreach ($expected as $worker) {
            if ($worker['db_pid'] !== null) {
                $pids[] = $worker['db_pid'];
            }
        }

        return array_values(array_unique($pids));
    }

    /**
     * @param  array<int, int>  $path
     * @param  array<string, mixed>|null  $target
     * @return array<string, mixed>
     */
    private function evidenceEntry(string $role, object $row, array $path, ?array $target, float $firstSeen): array
    {
        $blockers = self::parsePids((string) ($row->blockers ?? ''));

        return [
            'role' => $role,
            'pid' => (int) $row->pid,
            'db_pid' => (int) $row->pid,
            'application_name' => (string) $row->application_name,
            'state' => $row->state,
            'wait_event_type' => $row->wait_event_type,
            'wait_event' => $row->wait_event,
            'backend_xid' => $row->backend_xid !== null ? (string) $row->backend_xid : null,
            'xact_start' => $row->xact_start,
            'query_start' => $row->query_start,
            'state_change' => $row->state_change,
            'blockers' => $blockers,
            'direct_blockers' => $blockers,
            'blocker_path' => $path,
            'root_coordinator_pid' => $this->pid,
            'coordinator_pid' => $this->pid,
            'lock_classification' => 'row_lock',
            'lock_target' => $target,
            'target_verified' => $target !== null,
            'query' => (string) $row->query,
            'first_seen_at' => $firstSeen,
        ];
    }

    /**
     * @param  array<int, int>|null  $path
     * @param  array<string, mixed>|null  $target
     * @return array<string, mixed>
     */
    private function discardedEntry(?string $role, object $row, string $reason, ?array $path = null, ?array $target = null): array
    {
        return [
            'role' => $role,
            'db_pid' => (int) $row->pid,
            'application_name' => (string) ($row->application_name ?? ''),
            'wait_event_type' => $row->wait_event_type,
            'wait_event' => $row->wait_event,
            'backend_xid' => $row->backend_xid !== null ? (string) $row->backend_xid : null,
            'xact_start' => $row->xact_start,
            'query_start' => $row->query_start,
            'state_change' => $row->state_change,
            'blockers' => self::parsePids((string) ($row->blockers ?? '')),
            'blocker_path' => $path,
            'lock_classification' => self::classifyQuery((string) $row->query),
            'lock_target' => $target,
            'query' => (string) $row->query,
            'rejected_reason' => $reason,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<int, array<string, mixed>>
     */
    private static function collapseDiscarded(array $entries): array
    {
        $collapsed = [];

        foreach ($entries as $entry) {
            $key = $entry['db_pid'].'|'.$entry['rejected_reason'].'|'.$entry['query'];

            if (isset($collapsed[$key])) {
                $collapsed[$key]['occurrences']++;
                $collapsed[$key]['blocker_path'] = $entry['blocker_path'] ?? $collapsed[$key]['blocker_path'];
                $collapsed[$key]['lock_target'] = $entry['lock_target'] ?? $collapsed[$key]['lock_target'];

                continue;
            }

            $entry['occurrences'] = 1;
            $collapsed[$key] = $entry;
        }

        return array_values($collapsed);
    }

    /**
     * Prove the lock is on the same cases row. Tuple locks are used when
     * PostgreSQL exposes them; otherwise the XID a worker waits on must
     * belong to its direct blocker.
     *
     * @param  array<string, object>  $candidates
     * @param  array<string, array<int, int>>  $paths
     * @param  array<int, array<string, mixed>>  $locks
     * @return array{verified: bool, reason: string|null, targets: array<string, array<string, mixed>>, case_target: string|null}
     */
    private function verifyLockTargets(array $candidates, array $paths, array $locks): array
    {
        $locksByPid = [];
        $targets = [];

        foreach ($locks as $lock) {
            $locksByPid[(int) $lock['pid']][] = $lock;
        }

        foreach ($candidates as $role => $row) {
            $waiting = null;
            $heldTuple = null;

            foreach ($locksByPid[(int) $row->pid] ?? [] as $lock) {
                if (! $lock['granted'] && $lock['locktype'] === 'transactionid' && $waiting === null) {
                    $waiting = $lock;
                }
            }

            foreach ($locksByPid[(int) $row->pid] ?? [] as $lock) {
                if ($lock['locktype'] !== 'tuple' || ! self::isCasesRelation($lock)) {
                    continue;
                }

                if ($lock['granted']) {
                    $heldTuple ??= $lock;
                } elseif ($waiting === null) {
                    $waiting = $lock;
                }
            }

            $targets[$role] = [
                'waiting' => $waiting,
                'held_tuple' => $heldTuple,
                'case_target' => null,
            ];
        }

        // A row lock usually lives in the tuple header, so a granted tuple
        // lock may be absent for the coordinator and for the waiters.
        $tuples = [];
        $waitsOnCase = false;

        foreach ($locks as $lock) {
            if ($lock['locktype'] !== 'tuple' || ! self::isCasesRelation($lock)) {
                continue;
            }

            $tuples[self::tupleKey($lock)] = $lock;
            $waitsOnCase = $waitsOnCase || ! $lock['granted'];
        }

        if ($waitsOnCase) {
            if (count($tuples) > 1) {
                return [
                    'verified' => false,
                    'reason' => 'tuple lock menunjuk baris cases yang berbeda',
                    'targets' => $targets,
                    'case_target' => null,
                ];
            }

            $caseTarget = (string) array_key_first($tuples);

            foreach (array_keys($targets) as $role) {
                $targets[$role]['case_target'] = $caseTarget;
            }

            return ['verified' => true, 'reason' => null, 'targets' => $targets, 'case_target' => $caseTarget];
        }

        $backendXids = [];

        foreach ($candidates as $role => $row) {
            $backendXids[(int) $row->pid] = $row->backend_xid !== null ? (string) $row->backend_xid : null;
        }

        $coordinatorXid = $this->coordinatorXid;

        foreach ($locks as $lock) {
            if ((int) $lock['pid'] === $this->pid
                && $lock['locktype'] === 'transactionid'
                && $lock['granted']
                && $lock['transactionid'] !== null) {
                $coordinatorXid = (string) $lock['transactionid'];
                break;
            }
        }

        foreach ($candidates as $role => $row) {
            $waiting = $targets[$role]['waiting'];

            if ($waiting === null
                || $waiting['locktype'] !== 'transactionid'
                || $waiting['transactionid'] === null) {
                return [
                    'verified' => false,
                    'reason' => 'identitas lock target tidak terlihat di pg_locks',
                    'targets' => $targets,
                    'case_target' => null,
                ];
            }

            $directBlocker = $paths[$role][1] ?? null;
            $expected = $directBlocker === $this->pid
                ? $coordinatorXid
                : ($directBlocker !== null ? ($backendXids[$directBlocker] ?? null) : null);

            if ($expected === null || (string) $expected !== (string) $waiting['transactionid']) {
                return [
                    'verified' => false,
                    'reason' => 'transactionid yang ditunggu bukan milik blocker langsung',
                    'targets' => $targets,
                    'case_target' => null,
                ];
            }
        }

        return ['verified' => true, 'reason' => null, 'targets' => $targets, 'case_target' => null];
    }

    /**
     * @param  array<string, mixed>  $lock
     */
    private static function isCasesRelation(array $lock): bool
    {
        return ($lock['relation_name'] ?? null) === 'cases'
            && ($lock['relation_schema'] ?? null) === 'public';
    }

    /**
     * @param  array<string, mixed>  $lock
     */
    private static function tupleKey(array $lock): string
    {
        return ($lock['relation_oid'] ?? '0').':'.($lock['page'] ?? '?').':'.($lock['tuple'] ?? '?');
    }

    /**
     * Rows are fetched by name or PID, then verified against the active run_id
     * before they can count as evidence.
     *
     * @param  array<int, array<string, mixed>>  $workers
     * @return array<int, object>
     */
    private function activityRowsFor(array $workers): array
    {
        $names = [];
        $pids = [];
        foreach ($workers as $worker) {
            $name = trim((string) ($worker['application_name'] ?? ''));

            if ($name !== '') {
                $names[] = $name;
            }

            if (isset($worker['db_pid']) && (int) $worker['db_pid'] > 0) {
                $pids[] = (int) $worker['db_pid'];
            }
        }

        $conditions = [];
        $bindings = [];

        if ($names !== []) {
            $conditions[] = 'application_name in ('.implode(', ', array_fill(0, count($names), '?')).')';
            $bindings = array_merge($bindings, array_values(array_unique($names)));
        }

        if ($pids !== []) {
            $conditions[] = 'pid in ('.implode(', ', array_fill(0, count($pids), '?')).')';
            $bindings = array_merge($bindings, array_values(array_unique($pids)));
        }

        if ($conditions === []) {
            return [];
        }

        $this->clearStatsSnapshot();

        return $this->connection->select(
            "select pid,
                    application_name,
                    state,
                    wait_event_type,
                    wait_event,
                    backend_xid::text as backend_xid,
                    xact_start,
                    query_start,
                    state_change,
                    query,
                    extract(epoch from (now() - query_start)) as wait_seconds,
                    pg_blocking_pids(pid) as blockers
             from pg_stat_activity
             where datname = current_database()
               and pid <> pg_backend_pid()
               and (".implode(' or ', $conditions).')
             order by pid',
            $bindings,
        );
    }

    /**
     * PostgreSQL copies the backend-status array (state, query, and the set
     * of visible rows) into the transaction's memory on first use, while
     * wait_event and pg_blocking_pids stay live. Without this call a worker
     * that connects after the first read never appears and state/query stay
     * stuck on a statement that already finished.
     */
    private function clearStatsSnapshot(): void
    {
        $this->connection->select('select pg_stat_clear_snapshot()');
    }

    /**
     * Ready-file db_pid is the primary identity. When both the PID and the
     * application_name are known they must both match, so a stray session can
     * never borrow a worker's identity.
     *
     * @param  array<string, array{role: string, db_pid: int|null, application_name: string}>  $expected
     */
    private function matchWorker(object $row, array $expected): ?string
    {
        $name = (string) ($row->application_name ?? '');

        if (! $this->belongsToRun($name)) {
            return null;
        }

        foreach ($expected as $role => $worker) {
            $pidMatches = $worker['db_pid'] !== null && (int) $row->pid === $worker['db_pid'];
            $nameMatches = $worker['application_name'] !== '' && $name === $worker['application_name'];

            if ($worker['db_pid'] !== null && $worker['application_name'] !== '') {
                if ($pidMatches && $nameMatches) {
                    return (string) $role;
                }

                continue;
            }

            if ($pidMatches || $nameMatches) {
                return (string) $role;
            }
        }

        return null;
    }

    /**
     * Why this activity row is not valid proof of a cases row lock.
     *
     * @param  array<string, array{role: string, db_pid: int|null, application_name: string}>  $expected
     */
    private function rejectionReason(object $row, ?string $role): ?string
    {
        if ($role === null) {
            return 'pid/application_name tidak cocok dengan worker dan run aktif';
        }

        // Fresh snapshot only: state and query share one snapshot, so an idle
        // backend can no longer pass on the strength of its last query text.
        if ((string) ($row->state ?? '') !== 'active') {
            return 'state bukan active';
        }

        if ((string) ($row->wait_event_type ?? '') !== 'Lock') {
            return 'wait_event_type bukan Lock';
        }

        // The blocker is not checked here: a worker may wait behind another
        // worker of this run. resolveBlockerPath() proves the chain instead.
        $query = (string) $row->query;

        if (self::classifyQuery($query) === 'advisory_lock') {
            return 'advisory lock, bukan row lock cases';
        }

        if (! self::referencesCases($query)) {
            return 'query bukan terhadap tabel cases';
        }

        if (! self::hasLockingClause($query)) {
            return 'query bukan locking query (FOR UPDATE/FOR SHARE)';
        }

        return null;
    }

    /**
     * @param  array<string, array{role: string, db_pid: int|null, application_name: string}>  $expected
     */
    private function matchesKnownPid(object $row, array $expected): bool
    {
        foreach ($expected as $worker) {
            if ($worker['db_pid'] !== null && (int) $row->pid === $worker['db_pid']) {
                return true;
            }
        }

        return false;
    }

    private function belongsToRun(string $applicationName): bool
    {
        return str_starts_with($applicationName, self::applicationName($this->runId, ''));
    }

    /**
     * @param  array<int, array<string, mixed>>  $workers
     * @return array<string, array{role: string, db_pid: int|null, application_name: string}>
     */
    private static function normaliseWorkers(array $workers): array
    {
        $expected = [];

        foreach ($workers as $worker) {
            $role = (string) ($worker['role'] ?? '');

            if ($role === '') {
                continue;
            }

            $expected[$role] = [
                'role' => $role,
                'db_pid' => isset($worker['db_pid']) && (int) $worker['db_pid'] > 0
                    ? (int) $worker['db_pid']
                    : null,
                'application_name' => trim((string) ($worker['application_name'] ?? '')),
            ];
        }

        return $expected;
    }

    private static function classifyQuery(string $query): string
    {
        if (self::hasLockingClause($query)) {
            return 'row_lock';
        }

        if (str_contains(strtolower($query), 'pg_advisory')) {
            return 'advisory_lock';
        }

        return 'other_lock';
    }

    private static function hasLockingClause(string $query): bool
    {
        $normalised = strtolower($query);

        foreach (['for update', 'for no key update', 'for share', 'for key share'] as $clause) {
            if (str_contains($normalised, $clause)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detects the cases table in FROM/JOIN/UPDATE/INTO and in FOR UPDATE OF,
     * tolerating cases, "cases", public.cases, and "public"."cases".
     */
    private static function referencesCases(string $query): bool
    {
        $table = '(?:"?[a-z_][a-z0-9_]*"?\s*\.\s*)?"?cases"?(?![\w])';

        if (preg_match('/\b(?:from|join|update|into)\s+(?:only\s+)?'.$table.'/', strtolower($query)) === 1) {
            return true;
        }

        return preg_match('/\bfor\s+(?:no\s+key\s+)?(?:update|share|key\s+share)\s+of\s+'.$table.'/', strtolower($query)) === 1;
    }

    /**
     * PostgreSQL returns int[] as "{12,34}" through PDO.
     *
     * @return array<int, int>
     */
    private static function parsePids(string $raw): array
    {
        $trimmed = trim($raw, '{}');

        if ($trimmed === '') {
            return [];
        }

        return array_map('intval', explode(',', $trimmed));
    }

    private static function slug(string $value): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_]+/', '_', $value);
    }
}

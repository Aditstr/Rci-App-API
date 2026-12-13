<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concurrency\Support\StagingGuard;

/*
|--------------------------------------------------------------------------
| Preflight (read-only)
|--------------------------------------------------------------------------
|
| Verifies the staging connection, schema, and PostgreSQL capabilities the
| harness depends on. Creates no rows and changes no data.
|
*/

$app = require __DIR__.'/bootstrap.php';
StagingGuard::assert($app);

$checks = [];

$checks[] = conc_check('koneksi staging', function (): array {
    $row = DB::selectOne('select current_database() as db_name, current_user as db_user, version() as version');

    return [
        'ok' => $row->db_name === 'rci_staging' && $row->db_user === 'rci_staging_user',
        'actual' => ['database' => $row->db_name, 'username' => $row->db_user, 'version' => $row->version],
    ];
});

$tables = [
    'migrations',
    'users',
    'expert_profiles',
    'subscriptions',
    'cases',
    'consultation_assignments',
    'consultation_honoraria',
    'chat_messages',
    'audit_events',
    'compliance_flags',
    'personal_access_tokens',
];

$checks[] = conc_check('tabel wajib tersedia', function () use ($tables): array {
    $missing = array_values(array_filter($tables, fn (string $table): bool => ! Schema::hasTable($table)));

    return ['ok' => $missing === [], 'actual' => $missing === [] ? 'semua ada' : $missing];
});

$columns = [
    'users' => ['id', 'role', 'is_active', 'email_verified_at'],
    'expert_profiles' => ['id', 'user_id', 'license_number', 'verification_status', 'is_verified'],
    'subscriptions' => ['id', 'user_id', 'status', 'starts_at', 'ends_at'],
    'cases' => [
        'id', 'case_number', 'public_ref', 'client_id', 'title', 'description', 'category',
        'status', 'is_marketplace', 'payment_mode', 'consultation_status',
        'consultation_started_at', 'consultation_completed_at', 'consultation_consent_at',
        'consultation_consent_version',
    ],
    'consultation_assignments' => [
        'id', 'case_id', 'paralegal_id', 'active_case_id', 'status', 'assigned_at',
        'released_at', 'release_reason', 'accepted_via',
    ],
    'consultation_honoraria' => [
        'id', 'consultation_assignment_id', 'case_id', 'paralegal_id', 'period',
        'amount', 'status', 'funding_source',
    ],
    'chat_messages' => ['id', 'case_id', 'sender_id', 'message', 'attachments'],
    'audit_events' => ['id', 'subject_type', 'subject_id', 'actor_id', 'action', 'reason_code'],
];

$checks[] = conc_check('kolom wajib tersedia', function () use ($columns): array {
    $missing = [];

    foreach ($columns as $table => $required) {
        if (! Schema::hasTable($table)) {
            $missing[] = "{$table}: tabel tidak ada";

            continue;
        }

        foreach ($required as $column) {
            if (! Schema::hasColumn($table, $column)) {
                $missing[] = "{$table}.{$column}";
            }
        }
    }

    return ['ok' => $missing === [], 'actual' => $missing === [] ? 'semua ada' : $missing];
});

$checks[] = conc_check('public_ref bertipe uuid', function (): array {
    $row = DB::selectOne(
        "select data_type
         from information_schema.columns
         where table_schema = 'public' and table_name = 'cases' and column_name = 'public_ref'",
    );

    return ['ok' => ($row->data_type ?? null) === 'uuid', 'actual' => $row->data_type ?? null];
});

$checks[] = conc_check('unique index active_case_id tersedia', function (): array {
    $row = DB::selectOne(
        "select indexdef
         from pg_indexes
         where schemaname = 'public'
           and tablename = 'consultation_assignments'
           and indexdef ilike '%unique%'
           and indexdef ilike '%active_case_id%'",
    );

    return ['ok' => $row !== null, 'actual' => $row->indexdef ?? null];
});

$checks[] = conc_check('unique index public_ref tersedia', function (): array {
    $row = DB::selectOne(
        "select indexdef
         from pg_indexes
         where schemaname = 'public'
           and tablename = 'cases'
           and indexdef ilike '%unique%'
           and indexdef ilike '%public_ref%'",
    );

    return ['ok' => $row !== null, 'actual' => $row->indexdef ?? null];
});

$checks[] = conc_check('advisory lock bisa dipakai', function (): array {
    $key = random_int(1, 2_000_000_000);
    $locked = DB::selectOne('select pg_try_advisory_lock(?) as locked', [$key]);
    DB::select('select pg_advisory_unlock(?)', [$key]);

    return ['ok' => (bool) ($locked->locked ?? false), 'actual' => ['key' => $key]];
});

$checks[] = conc_check('pg_stat_activity dan pg_blocking_pids bisa dibaca', function (): array {
    $row = DB::selectOne(
        'select count(*) as sessions, pg_blocking_pids(pg_backend_pid()) as blockers from pg_stat_activity where datname = current_database()',
    );

    return [
        'ok' => $row !== null,
        'actual' => ['sessions' => (int) ($row->sessions ?? 0), 'blockers' => $row->blockers ?? null],
    ];
});

$checks[] = conc_check('jumlah migration', function (): array {
    $count = (int) DB::table('migrations')->count();

    return ['ok' => $count > 0, 'actual' => $count];
});

$failed = array_values(array_filter($checks, fn (array $check): bool => ! $check['ok']));

$report = [
    'ok' => $failed === [],
    'checks' => $checks,
];

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";

foreach ($checks as $check) {
    printf("%s %s\n", $check['ok'] ? 'OK   ' : 'GAGAL', $check['name']);
}

exit($report['ok'] ? 0 : 1);

/**
 * @return array{name: string, ok: bool, actual: mixed}
 */
function conc_check(string $name, callable $probe): array
{
    try {
        $result = $probe();
    } catch (\Throwable $e) {
        return ['name' => $name, 'ok' => false, 'actual' => $e::class.': '.$e->getMessage()];
    }

    return ['name' => $name, 'ok' => (bool) $result['ok'], 'actual' => $result['actual'] ?? null];
}

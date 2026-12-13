<?php

declare(strict_types=1);

namespace Tests\Concurrency\Support;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

/**
 * Refuses to run unless the process is pointed at the staging database
 * with an explicit opt-in. Runs before any fixture write.
 */
final class StagingGuard
{
    private const REQUIRED_DATABASE = 'rci_staging';

    private const REQUIRED_USERNAME = 'rci_staging_user';

    public static function assert(Application $app): void
    {
        $failures = [];

        if ($app->environment('production')) {
            $failures[] = 'APP_ENV=production ditolak.';
        }

        if (! $app->environment('staging')) {
            $failures[] = 'APP_ENV harus staging, sekarang: '.$app->environment();
        }

        if (env('RCI_CONCURRENCY_ALLOW') !== '1') {
            $failures[] = 'RCI_CONCURRENCY_ALLOW harus bernilai 1.';
        }

        $cachedConfig = $app->getCachedConfigPath();
        if (is_file($cachedConfig)) {
            $failures[] = "Configuration cache terdeteksi ({$cachedConfig}). Hapus cache config agar environment eksplisit tidak tertimpa.";
        }

        $default = $app['config']->get('database.default');
        $connection = $app['config']->get("database.connections.{$default}", []);

        if (($connection['driver'] ?? null) !== 'pgsql') {
            $failures[] = 'Driver database harus pgsql, sekarang: '.($connection['driver'] ?? 'tidak ada');
        }

        if (($connection['database'] ?? null) !== self::REQUIRED_DATABASE) {
            $failures[] = 'Database harus '.self::REQUIRED_DATABASE.', sekarang: '.($connection['database'] ?? 'tidak ada');
        }

        if (($connection['username'] ?? null) !== self::REQUIRED_USERNAME) {
            $failures[] = 'Username harus '.self::REQUIRED_USERNAME.', sekarang: '.($connection['username'] ?? 'tidak ada');
        }

        if ($failures !== []) {
            self::abort($failures);
        }

        // Config alone can be overridden by a URL or a stale cache. Verify the
        // live session with a read-only query before anything is written.
        $session = DB::selectOne('select current_database() as db_name, current_user as db_user');

        if (($session->db_name ?? null) !== self::REQUIRED_DATABASE) {
            $failures[] = 'Koneksi aktif bukan '.self::REQUIRED_DATABASE.'.';
        }

        if (($session->db_user ?? null) !== self::REQUIRED_USERNAME) {
            $failures[] = 'Koneksi aktif bukan '.self::REQUIRED_USERNAME.'.';
        }

        if ($failures !== []) {
            self::abort($failures);
        }
    }

    /**
     * @param  array<int, string>  $failures
     */
    private static function abort(array $failures): never
    {
        fwrite(STDERR, "STAGING GUARD MENOLAK PROSES:\n - ".implode("\n - ", $failures)."\n");

        exit(2);
    }
}

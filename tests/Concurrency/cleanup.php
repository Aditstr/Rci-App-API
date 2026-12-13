<?php

declare(strict_types=1);

use Tests\Concurrency\Support\Cli;
use Tests\Concurrency\Support\Cleanup;
use Tests\Concurrency\Support\Manifest;
use Tests\Concurrency\Support\StagingGuard;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';
require_once __DIR__.'/Support/Cli.php';

/*
|--------------------------------------------------------------------------
| Cleanup CLI
|--------------------------------------------------------------------------
|
| Deletes only the IDs recorded in a run manifest, in foreign-key order.
| Use this when a run used --keep or when a coordinator crashed mid-run.
|
*/

$options = Cli::options($argv);

$manifestPath = $options['manifest'] ?? null;

if ($manifestPath === null) {
    fwrite(STDERR, "Penggunaan: php tests/Concurrency/cleanup.php --manifest=tests/Concurrency/manifests/<run_id>/manifest.json\n");
    exit(3);
}

$app = require __DIR__.'/bootstrap.php';
StagingGuard::assert($app);

try {
    $manifest = Manifest::load($manifestPath);
    $report = (new Cleanup($manifest))->run();
} catch (\Throwable $e) {
    fwrite(STDERR, 'Cleanup gagal: '.$e->getMessage()."\n");
    exit(3);
}

$report['manifest'] = $manifest->path();
$report['run_id'] = $manifest->runId();

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";

if (! $report['ok']) {
    fwrite(STDERR, "Cleanup tidak lengkap. Periksa laporan di atas sebelum menjalankan run berikutnya.\n");

    exit(1);
}

exit(0);

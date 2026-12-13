<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;

/*
|--------------------------------------------------------------------------
| Concurrency harness bootstrap
|--------------------------------------------------------------------------
|
| Boots the real application once per OS process so every worker owns its
| own PDO connection. No test trait, no RefreshDatabase, no in-memory DB.
|
*/

$basePath = dirname(__DIR__, 2);

require_once $basePath.'/vendor/autoload.php';

foreach ([
    'Support/Cli.php',
    'Support/StagingGuard.php',
    'Support/Manifest.php',
    'Support/FixtureFactory.php',
    'Support/PostgresGate.php',
    'Support/Assertions.php',
    'Support/Cleanup.php',
] as $supportFile) {
    require_once __DIR__.'/'.$supportFile;
}

/** @var \Illuminate\Foundation\Application $app */
$app = require $basePath.'/bootstrap/app.php';

$app->make(ConsoleKernel::class)->bootstrap();

// Runtime-only overrides: keep staging side effects (cache, queue, broadcast)
// out of the database and out of external services.
$app['config']->set('cache.default', 'array');
$app['config']->set('session.driver', 'array');
$app['config']->set('queue.default', 'sync');
$app['config']->set('app.debug', false);

if (array_key_exists('log', (array) $app['config']->get('broadcasting.connections', []))) {
    $app['config']->set('broadcasting.default', 'log');
}

return $app;

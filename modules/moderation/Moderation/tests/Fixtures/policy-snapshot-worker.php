<?php

declare(strict_types=1);

use Edufy\Outbox\PolicySnapshot;
use Edufy\Testing\ServiceWorker;
use Illuminate\Support\Facades\DB;

$appRoot = getenv('EDUFY_TEST_APP');
if (! is_string($appRoot) || $appRoot === '' || getenv('APP_ENV') !== 'testing') {
    throw new RuntimeException('Policy snapshot worker requires the canonical test app.');
}
require $appRoot.'/vendor/autoload.php';
ServiceWorker::boot();
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$login = DB::selectOne('SELECT session_user AS login')->login;
if ($login !== 'moderation_runtime' || DB::transactionLevel() !== 0) {
    throw new RuntimeException('Policy snapshot worker requires an actual moderation runtime session.');
}
DB::select('SELECT set_config(?, ?, false)', ['application_name', $input['name']]);
DB::statement("SET lock_timeout TO '15s'");
DB::statement("SET statement_timeout TO '20s'");
$store = app(PolicySnapshot::class);
if ($input['phase'] === 'new') {
    DB::transaction(function () use ($store, $input): void {
        $store->remember('platform', null, 7, ['concurrency.key' => 7], []);
        file_put_contents($input['directory'].'/locked', '1');
        $deadline = microtime(true) + 15;
        while (! is_file($input['directory'].'/release')) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Policy snapshot worker release barrier timed out.');
            }
            usleep(10_000);
        }
    });
} elseif ($input['phase'] === 'old') {
    $store->remember('platform', null, 6, ['concurrency.key' => 6], []);
} else {
    throw new RuntimeException('Unknown policy snapshot worker phase.');
}
echo json_encode(['login' => $login, 'version' => (int) $store->lastKnown('platform', null)->version,
    'backend_pid' => DB::selectOne('SELECT pg_backend_pid() AS pid')->pid], JSON_THROW_ON_ERROR);

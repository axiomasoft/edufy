<?php

declare(strict_types=1);

use Billing\Application\Webhooks\ProcessWebhookEvent;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== 'edufy_test' || getenv('FILESYSTEM_DISK') !== 'testing') {
    throw new LogicException('Unsafe webhook worker environment.');
}

require dirname(__DIR__, 5).'/vendor/autoload.php';
$app = require dirname(__DIR__, 5).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['cache.default' => 'array']);

if (! $app->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'edufy_test' || config('filesystems.default') !== 'testing') {
    throw new LogicException('Unsafe webhook worker configuration.');
}

[$script, $configPath, $slot] = $argv;
/** @var array{webhook_id:string,barrier:string} $config */
$config = json_decode((string) file_get_contents($configPath), true, flags: JSON_THROW_ON_ERROR);
DB::select("SELECT set_config('application_name', ?, false)", ['edufy-webhook-'.$slot]);

$await = function () use ($config): void {
    $deadline = microtime(true) + 12;
    while (! is_file($config['barrier'].'/release')) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Webhook barrier timeout.');
        }
        usleep(5000);
    }
};

file_put_contents($config['barrier'].'/ready-'.$slot, '1');
$await();

try {
    app(ProcessWebhookEvent::class)->execute(webhookId: $config['webhook_id']);
    $result = ['slot' => $slot, 'result' => 'ok'];
} catch (Throwable $exception) {
    $result = ['slot' => $slot, 'result' => 'error', 'message' => $exception->getMessage()];
}

echo json_encode($result, JSON_THROW_ON_ERROR);

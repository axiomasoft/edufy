<?php

declare(strict_types=1);

use Billing\Application\Webhooks\ProcessWebhookEvent;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestResourceGuard;

$root = dirname(__DIR__, 5);
require $root.'/tests/bootstrap.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['cache.default' => 'array']);
TestResourceGuard::assertSafe($app);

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

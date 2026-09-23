<?php

declare(strict_types=1);

use Billing\Contracts\CreditLedger;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Contracts\TenantContext;

if (getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== 'edufy_test' || getenv('FILESYSTEM_DISK') !== 'testing') {
    throw new LogicException('Unsafe ledger worker environment.');
}

require dirname(__DIR__, 5).'/vendor/autoload.php';
$app = require dirname(__DIR__, 5).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['cache.default' => 'array']);

if (! $app->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'edufy_test' || config('filesystems.default') !== 'testing') {
    throw new LogicException('Unsafe ledger worker configuration.');
}

[$script, $configPath, $slot] = $argv;
/** @var array{account_id:string,barrier:string,amount:string} $config */
$config = json_decode((string) file_get_contents($configPath), true, flags: JSON_THROW_ON_ERROR);
DB::select("SELECT set_config('application_name', ?, false)", ['edufy-ledger-'.$slot]);

$await = function () use ($config): void {
    $deadline = microtime(true) + 12;
    while (! is_file($config['barrier'].'/release')) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Ledger barrier timeout.');
        }
        usleep(5000);
    }
};

$result = app(TenantContext::class)->runPlatform(function () use ($config, $await, $slot): array {
    file_put_contents($config['barrier'].'/ready-'.$slot, '1');
    $await();
    $referenceId = (string) Str::uuid7();

    try {
        app(CreditLedger::class)->consume(
            accountId: $config['account_id'],
            amount: $config['amount'],
            referenceType: 'ledger_probe',
            referenceId: $referenceId,
        );

        return ['slot' => $slot, 'result' => 'ok', 'reference_id' => $referenceId];
    } catch (Throwable $exception) {
        return ['slot' => $slot, 'result' => 'error', 'message' => $exception->getMessage()];
    }
});

echo json_encode($result, JSON_THROW_ON_ERROR);

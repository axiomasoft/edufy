<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Journal\Application\Homework\ConfirmAiCheck;
use Journal\Application\Homework\RejectAiCheck;
use Edufy\Kernel\Tenancy\TenantContext;
use Tests\Support\TestResourceGuard;

$root = dirname(__DIR__, 7);
require_once $root.'/tests/Support/TestResourceGuard.php';
TestResourceGuard::configure();
$expectedDatabase = TestResourceGuard::databaseName();

if (getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== $expectedDatabase || getenv('FILESYSTEM_DISK') !== 'testing') {
    throw new LogicException('Unsafe homework AI-check worker environment.');
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
TestResourceGuard::assertSafe($app);

if (! $app->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== $expectedDatabase || config('filesystems.default') !== 'testing') {
    throw new LogicException('Unsafe homework AI-check worker configuration.');
}

[$script, $configPath, $slot, $operation] = $argv;
/** @var array{submission_id:string,school_id:string,teacher_id:string,barrier:string} $config */
$config = json_decode((string) file_get_contents($configPath), true, flags: JSON_THROW_ON_ERROR);
DB::select("SELECT set_config('application_name', ?, false)", ['edufy-homework-ai-'.$slot]);

$await = function () use ($config): void {
    $deadline = microtime(true) + 12;
    while (! is_file($config['barrier'].'/release')) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Homework AI-check barrier timeout.');
        }
        usleep(5000);
    }
};

file_put_contents($config['barrier'].'/ready-'.$slot, '1');
$await();

try {
    app(TenantContext::class)->runForSchool(
        schoolId: $config['school_id'],
        operation: function () use ($config, $operation): void {
            if ($operation === 'confirm') {
                app(ConfirmAiCheck::class)->confirm(
                    submissionId: $config['submission_id'],
                    actorId: $config['teacher_id'],
                    value: '5',
                );

                return;
            }

            app(RejectAiCheck::class)->reject(
                submissionId: $config['submission_id'],
                actorId: $config['teacher_id'],
                reason: 'Конкурентный отказ.',
            );
        },
    );
    $result = ['slot' => $slot, 'result' => 'ok', 'operation' => $operation];
} catch (Throwable $exception) {
    $result = [
        'slot' => $slot,
        'result' => 'error',
        'operation' => $operation,
        'message' => $exception->getMessage(),
    ];
}

echo json_encode($result, JSON_THROW_ON_ERROR);

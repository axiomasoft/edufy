<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

// Безопасный DDL-вход: 2026.08.06-EDUFY-BUILD P1.4, восстановление prerequisite P1.3.
foreach (['APP_ENV' => 'testing', 'DB_DATABASE' => 'edufy_test', 'DB_URL' => '', 'FILESYSTEM_DISK' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $key => $value) {
    $_SERVER[$key] = $value;
    $_ENV[$key] = $value;
    putenv("{$key}={$value}");
}

require dirname(__DIR__).'/vendor/autoload.php';

if (is_file(dirname(__DIR__).'/bootstrap/cache/config.php')) {
    throw new RuntimeException('DDL тестов запрещён при закэшированной конфигурации приложения.');
}

$app = require dirname(__DIR__).'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$connection = $app['db']->connection();
$database = $connection->selectOne('SELECT current_database() AS name')->name;
$root = $app['config']->get('filesystems.disks.testing.root');

if (! preg_match('/^[a-z0-9_]+_test$/D', $database) || $app->environment() !== 'testing'
    || $app['config']->get('filesystems.default') !== 'testing'
    || $root !== $app->storagePath('framework/testing')) {
    throw new RuntimeException('DDL требует фактическую БД *_test и изолированный testing storage.');
}

exit($kernel->handle(
    input: new ArgvInput($argv),
    output: new ConsoleOutput,
));

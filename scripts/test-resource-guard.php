<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Tests\Support\TestResourceGuard;

require_once dirname(__DIR__).'/tests/Support/TestResourceGuard.php';

TestResourceGuard::configure();

require dirname(__DIR__).'/vendor/autoload.php';

try {
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    TestResourceGuard::assertSafe($app);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
}

echo 'TEST_RESOURCE_OK '.TestResourceGuard::databaseName().PHP_EOL;

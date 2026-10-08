<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Tests\Support\TestResourceGuard;

require_once dirname(__DIR__).'/tests/Support/TestResourceGuard.php';

TestResourceGuard::configure();

require dirname(__DIR__).'/vendor/autoload.php';

try {
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    TestResourceGuard::assertSafe($app);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
}

exit($kernel->handle(
    input: new ArgvInput($argv),
    output: new ConsoleOutput,
));

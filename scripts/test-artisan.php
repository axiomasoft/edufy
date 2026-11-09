<?php

declare(strict_types=1);
use Tests\Support\TestResourceGuard;

require_once dirname(__DIR__).'/tests/Support/TestResourceGuard.php';

TestResourceGuard::configure();

$arguments = array_slice($argv, 1);
if (in_array('--parallel', $arguments, true)) {
    throw new RuntimeException('--parallel закрыт до проверки отдельного process-token resource contract.');
}

$manifestArguments = array_values(array_filter(
    $arguments,
    static fn (string $argument): bool => str_starts_with($argument, '--module-manifest='),
));

if (count($manifestArguments) > 1) {
    throw new RuntimeException('Module runner accepts exactly one manifest.');
}

if ($manifestArguments === []) {
    $command = array_merge([PHP_BINARY, 'artisan', 'test'], $arguments);
} else {
    $manifest = substr($manifestArguments[0], strlen('--module-manifest='));
    $manifestReal = realpath($manifest);
    $storageRoot = realpath(TestResourceGuard::storageRoot());

    if ($manifestReal === false || $storageRoot === false
        || ! str_starts_with($manifestReal, $storageRoot.'/')) {
        throw new RuntimeException('Module manifest must be a regular file inside the current run-scoped storage.');
    }

    $arguments = array_values(array_filter(
        $arguments,
        static fn (string $argument): bool => ! str_starts_with($argument, '--module-manifest='),
    ));
    $command = array_merge(
        [PHP_BINARY, 'vendor/pestphp/pest/bin/pest', "--configuration={$manifestReal}"],
        $arguments,
    );
}
$escaped = implode(' ', array_map(escapeshellarg(...), $command));

passthru($escaped, $exitCode);

exit($exitCode);

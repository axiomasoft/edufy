<?php

declare(strict_types=1);

$environment = [
    'APP_ENV' => 'testing',
    'DB_DATABASE' => 'edufy_test',
    'FILESYSTEM_DISK' => 'testing',
];

foreach ($environment as $key => $value) {
    putenv("{$key}={$value}");
}

$arguments = array_slice($argv, 1);
$command = array_merge([PHP_BINARY, 'artisan', 'test'], $arguments);
$escaped = implode(' ', array_map(escapeshellarg(...), $command));

passthru($escaped, $exitCode);

exit($exitCode);

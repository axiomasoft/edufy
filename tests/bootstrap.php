<?php

foreach ([
    'APP_ENV' => 'testing',
    'DB_DATABASE' => 'edufy_test',
    'FILESYSTEM_DISK' => 'testing',
] as $key => $value) {
    $_SERVER[$key] = $value;
    $_ENV[$key] = $value;
    putenv("{$key}={$value}");
}

require __DIR__.'/../vendor/autoload.php';

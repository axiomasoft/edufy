<?php

declare(strict_types=1);

// Laravel merges these named connections with its standard database configuration.
// db migrate supplies the migrator's credentials to the default pgsql connection.
$common = [
    'driver' => 'pgsql',
    'host' => env('DB_HOST', '127.0.0.1'),
    'port' => env('DB_PORT', '5432'),
    'database' => env('DB_DATABASE', 'edufy'),
    'charset' => 'utf8',
    'prefix' => '',
    'search_path' => 'commerce',
    'sslmode' => env('DB_SSLMODE', 'prefer'),
];

return [
    'connections' => [
        'commerce' => [
            'username' => env('DB_RUNTIME_USERNAME', 'commerce_runtime'),
            'password' => env('DB_RUNTIME_PASSWORD', env('DB_USERNAME') === 'commerce_runtime' ? env('DB_PASSWORD') : null),
        ] + $common,
        'commerce_maintenance' => [
            'host' => env('DB_MAINTENANCE_HOST', $common['host']),
            'port' => env('DB_MAINTENANCE_PORT', $common['port']),
            'database' => env('DB_MAINTENANCE_DATABASE', $common['database']),
            'username' => env('DB_MAINTENANCE_USERNAME', 'commerce_maintenance'),
            'password' => env('DB_MAINTENANCE_PASSWORD'),
        ] + $common,
    ],
];

<?php

declare(strict_types=1);

return [
    'runtime_profile' => 'laravel-scoped',
    'central_connection' => env('DB_CONNECTION', 'pgsql'),
    'cache_stores' => ['tenant'],
    'central_cache_stores' => ['central'],
    'facilities' => [
        'database' => false,
        'cache' => true,
        'session' => false,
        'storage' => false,
    ],
    'shared' => [
        'database' => [
            'owner' => 'edufy:runtime',
            'purpose' => 'edufy:12-schema-pg19-k1-k2-and-tenant-sql-guard',
        ],
        'session' => [
            'owner' => 'edufy:runtime',
            'purpose' => 'edufy:per-service-cookie-isolation',
        ],
        'storage' => [
            'owner' => 'edufy:files-vaulter',
            'purpose' => 'edufy:vaulter-cas-and-k2-custody',
        ],
    ],
];

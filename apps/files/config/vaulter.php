<?php

declare(strict_types=1);

use Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver;

return [
    'database' => [
        'connection' => env('VAULTER_DB_CONNECTION', config('database.default')),
        'table_prefix' => 'v_',
        'write_guard' => true,
    ],
    'ids' => ['strategy' => 'uuid7', 'host_keys' => 'uuid'],
    'tenancy' => ['enabled' => true, 'resolver' => EdufyVaulterTenantResolver::class, 'rls' => true],
    'modules' => ['core' => true, 'media' => true, 'drive' => true, 'documents' => true, 'collaboration' => true, 'sheets-realtime' => true],
];

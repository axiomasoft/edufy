<?php

declare(strict_types=1);

/**
 * Эталон конфигурации axiomasoft/tenant-laravel (config/tenant.php) для всех 14 сервисов Edufy.
 *
 * Проверено против Tenant\Laravel\Internal\Facilities\FacilitiesValidator::assertValid():
 * 1. runtime_profile строго 'laravel-scoped' и facilities.database строго false
 *    (axiomasoft/tenant-postgres ЗАПРЕЩЁН во всех 14 сервисах — ломает единую 12-схемную PG19 БД и K1/K2).
 * 2. Для каждого отключённого facility (database, session, storage) в shared указаны непустые owner и purpose.
 * 3. При facilities.cache = true RuntimeServiceProvider::register() обязан гарантировать в config('cache'):
 *      - 'default' => 'tenant' (ОБЯЗАТЕЛЬНО входит в tenant.cache_stores!)
 *      - 'stores.tenant'  => ['driver' => env('APP_ENV') === 'testing' ? 'array' : 'redis', 'connection' => 'cache', 'lock_connection' => 'default']
 *      - 'stores.central' => ['driver' => env('APP_ENV') === 'testing' ? 'array' : 'redis', 'connection' => 'cache', 'lock_connection' => 'default']
 *      - 'stores.edufy_session' => ['driver' => 'redis', 'connection' => 'session'] (отдельно от cache_stores и central_cache_stores!)
 *    И в config('session'):
 *      - 'store' => 'edufy_session' (не совпадает ни с 'tenant', ни с 'central', ни с cache.default!).
 *    Благодаря этому tenant и central НИКОГДА не пересекаются даже при CACHE_STORE=tenant.
 */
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
            'purpose' => 'edufy:per-service-cookie-isolation-and-dedicated-session-store',
        ],
        'storage' => [
            'owner' => 'edufy:files-vaulter',
            'purpose' => 'edufy:vaulter-cas-and-k2-custody',
        ],
    ],
];

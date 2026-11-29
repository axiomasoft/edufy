<?php

declare(strict_types=1);

use Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver;
use Vaulter\Events\Outbox\Models\OutboxEvent;
use Vaulter\Schema\AutoIncrementIds;
use Vaulter\Schema\UlidIds;
use Vaulter\Schema\Uuid7Ids;

/**
 * Эталон конфигурации Vaulter Core для apps/files/config/vaulter.php.
 *
 * ВАЖНО:
 * 1. Ключи строго соответствуют закрытому allowlist `Vaulter\Configuration\VaulterOptions::fromArray()`
 *    (11 корневых ключей: `database`, `ids`, `tenancy`, `security`, `modules`, `routes`, `outbox`,
 *    `idempotency`, `schedule`, `observability`, `models` — любые неизвестные ключи отклоняются
 *    `ConfigurationValidator::rejectUnknownKeys()` на старте приложения!).
 * 2. Параметры Media, Drive и спутников НЕ смешиваются в этот файл — они живут отдельно в
 *    `config/vaulter-media.php`, `config/vaulter-drive.php` и файлах спутников (`vaulter-satellites.edufy.php`).
 * 3. Хост-параметр Edufy `edufy_platform_tenant_uuid` (`env('VAULTER_EDUFY_PLATFORM_TENANT_UUID',
 *    '00000000-0000-7000-8000-000000000001')`), возвращаемый `toVaulterHostUuid()` для `platform`-скоупа
 *    (строго 36-символьный lowercase UUID, НИКОГДА `'school:<uuid>'` или `'platform:installation'`),
 *    размещается в хостовом `apps/files/config/files.php` (`files.vaulter.edufy_platform_tenant_uuid`),
 *    чтобы не нарушать строгий `rejectUnknownKeys()` в `VaulterOptions`.
 * 4. В `config/packman.php` ДОЛЖНО быть установлено `'schema' => ['auto_load_migrations' => false]`,
 *    чтобы `Vaulter\Modules\ModuleApplier::schema()` не регистрировал миграции в обход owner-обёртки Files.
 * 5. Инвентаризация таблиц активного профиля по умолчанию (`modules.webhooks = false`):
 *    - 31 активная базовая таблица `v_*` (Core 4 + Media 2 + Drive 18 + Documents 7)
 *      [+ 2 опциональные таблицы Webhooks `v_webhook_endpoints`, `v_webhook_deliveries` ТОЛЬКО при
 *      `modules.webhooks = true` = 33 известных базовых таблицы]
 *    - + 43 таблицы спутников `v_*` (Spec 11)
 *    - = 74 активных таблицы `v_*` в целевом профиле (76 известных таблиц во всех 5 репозиториях).
 * 6. Host SPI, регистрируемые в контейнере `FilesServiceProvider`:
 *    - `Vaulter\Contracts\Tenancy\TenantResolver` + `ResolvesOwnerTenant` -> `EdufyVaulterTenantResolver`
 *    - `Vaulter\Media\Encryption\KeyManagementPort` -> `EdufyKeyManagementPort`
 *    - `Vaulter\Media\Contracts\Cas\ContentScanner` -> `ClamAvContentScanner` (prod) / `DeterministicTestScanner` (non-prod)
 *    - `Vaulter\Media\Contracts\Cas\DirectContentUrlSigner` -> `S3DirectContentUrlSigner` (только незашифрованные блобы)
 *    - `Vaulter\Drive\Contracts\Security\NodeDeletionGuard` -> `EdufyLegalHoldDeletionGuard`
 */
return [
    'database' => [
        // Все таблицы v_* размещаются в owner-схеме `files` через подключение `pgsql` сервиса apps/files.
        // Значение ДОЛЖНО совпадать с vaulter-ai.database.connection (AiDocumentsSchema::assertSameConnectionAsCore()).
        'connection' => env('VAULTER_DB_CONNECTION', env('DB_CONNECTION', 'pgsql')),
        'table_prefix' => env('VAULTER_TABLE_PREFIX', 'v_'),
        // Запрет прямой записи в Eloquent-модели Vaulter в обход операций Vaulter (defense-in-depth).
        'write_guard' => (bool) env('VAULTER_DB_WRITE_GUARD', true),
    ],

    'ids' => [
        // Обязательно uuid7 (совпадает с K1/UUIDv7 и PG 18+/19 uuidv7()). Дефолт upstream ('ulid') НЕ подходит.
        'strategy' => env('VAULTER_ID_STRATEGY', 'uuid7'),
        // Обязательно uuid: HostKeyColumns::add() и HostKeyColumns::sqlType('pgsql') создают колонки `uuid`,
        // куда EdufyVaulterTenantResolver::toVaulterHostUuid() передаёт строго 36-символьный UUID.
        'host_keys' => env('VAULTER_HOST_KEYS', 'uuid'),
        'strategies' => [
            'bigint' => AutoIncrementIds::class,
            'ulid' => UlidIds::class,
            'uuid7' => Uuid7Ids::class,
        ],
    ],

    'tenancy' => [
        // Обязательно true: каждый запрос к Vaulter требует валидный 36-char UUID из EdufyVaulterTenantResolver.
        'enabled' => true,
        'resolver' => EdufyVaulterTenantResolver::class,
        // Транзакционный GUC PostgreSQL: SELECT set_config('vaulter.tenant_id', ?, true).
        'rls' => (bool) env('VAULTER_TENANCY_RLS', true),
    ],

    'security' => [
        'accepted_risks' => [],
    ],

    // Карта активации модулей уровня процесса (`VaulterPluginActivationGate` — process-global!).
    // Per-tenant тарификация (`Tariffler`) НЕ выполняется через этот массив и НЕ через статический
    // `Profile::documentTypes()` — она применяется в рантайме на review/exchange/sheets/ai операциях,
    // в `TarifflerVaulterAiHostPolicy` и в обоих раздельных декораторах `CollaborationProtocolDriver`
    // (`yjs` -> `vaulter.collab.realtime` и `univer-sheets` -> `vaulter.sheets.realtime`).
    'modules' => [
        'core' => true,
        'media' => true,
        'drive' => true,
        'documents' => (bool) env('VAULTER_MOD_DOCUMENTS', true),
        // OptIn-модуль: активируется при наличии @vaulter/collaboration-hub, отдельных jwt_keys и webhook_secret.
        'collaboration' => (bool) env('VAULTER_MOD_COLLABORATION', false),
        'review' => (bool) env('VAULTER_MOD_REVIEW', true),
        'exchange' => (bool) env('VAULTER_MOD_EXCHANGE', true),
        'sheets' => (bool) env('VAULTER_MOD_SHEETS', true),
        // OptIn-модуль: требует активного collaboration и @vaulter/sheets-realtime sidecar (port 3101, univer-sheets).
        'sheets-realtime' => (bool) env('VAULTER_MOD_SHEETS_REALTIME', false),
        // По умолчанию выключен (31 активная базовая таблица v_*; при true добавляются 2 таблицы Webhooks -> 33).
        'webhooks' => false,
    ],

    'routes' => [
        'prefix' => env('VAULTER_ROUTE_PREFIX', 'api/vaulter'),
        'middleware' => [
            'authenticated' => ['api', 'edufy.wire.actor'],
            'public' => ['api'],
            'hub' => ['api'],
        ],
        'rate_limits' => [
            'public' => (int) env('VAULTER_RATE_LIMIT_PUBLIC_PER_MINUTE', 60),
            'uploads' => (int) env('VAULTER_RATE_LIMIT_UPLOADS_PER_MINUTE', 120),
        ],
    ],

    'outbox' => [
        'settle_window_seconds' => 300,
        'retention_seconds' => 604800,
        'max_consumer_hold_seconds' => 604800,
        'dead_retention_seconds' => 2592000,
        'lease_seconds' => 60,
        'batch' => 100,
        'max_attempts' => 10,
        'backoff_base_seconds' => 2,
        'backoff_cap_seconds' => 3600,
    ],

    'idempotency' => [
        'ttl_seconds' => 86400,
    ],

    'schedule' => [
        'enabled' => (bool) env('VAULTER_SCHEDULE_ENABLED', true),
        'outbox_relay' => 'everyMinute',
        'outbox_prune' => 'hourly',
        'idempotency_prune' => 'dailyAt:03:30',
    ],

    'observability' => [
        'enabled' => (bool) env('VAULTER_OBSERVABILITY_ENABLED', true),
        'recorder' => env('VAULTER_OBSERVABILITY_RECORDER'),
        'tracing' => [
            'enabled' => (bool) env('VAULTER_TRACING_ENABLED', false),
            'recorder' => env('VAULTER_TRACING_RECORDER'),
        ],
    ],

    'models' => [
        'outbox' => OutboxEvent::class,
    ],
];

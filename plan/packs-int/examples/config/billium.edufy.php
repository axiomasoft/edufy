<?php

declare(strict_types=1);

/**
 * Эталон конфигурации Billium в apps/commerce/config/billium.php (P5.1, v3.0).
 *
 * КРИТИЧНО (Audit B #1, #2; Audit B2 #8, #48):
 * BilliumOptions::fromArray() применяет ЗАКРЫТУЮ схему (rejectUnknownKeys на каждом уровне).
 * В этом файле допускаются ТОЛЬКО валидные BilliumOptions::TOP_KEYS (17 штатных ключей +
 * `schema`, добавляемый в upstream P4.3 PR-0 вместе с параметризацией `LockSet` и `OnlineDdl`
 * для установки всех `billium_*` в owner-схему `commerce` с нулём объектов в `public`).
 *
 * Оба Laravel-подключения (`commerce` и `commerce_maintenance`) явно регистрируются в
 * `apps/commerce/config/database.php` с раздельными учётными данными ролей `commerce_runtime`
 * и `commerce_maintenance`.
 *
 * Все настройки хоста Edufy (`default_seller_ref`, `environment`, `expected_spec_revision`,
 * `financial_session_authority`, матрица RLS, датированная налоговая политика РФ,
 * 402-ФЗ ст. 29 и привязки SPI-адаптеров `Billing\Infrastructure\Billium\Runtime\*`) вынесены в:
 *   - apps/commerce/config/edufy-billing-host.php (эталон: examples/config/edufy-billing-host.php)
 *   - Billing\BillingServiceProvider (контейнерные привязки SPI).
 */
return [
    // Каноническое runtime-подключение apps/commerce (роль commerce_runtime, зарегистрировано в config/database.php).
    'connection' => env('BILLIUM_DB_CONNECTION', 'commerce'),

    // Upstream P4.3 PR-0: целевая PostgreSQL-схема для 29 миграций, runtime SQL, LockSet, OnlineDdl и RuntimeGrants.
    'schema' => env('BILLIUM_DB_SCHEMA', 'commerce'),

    'installation_ref' => env('BILLIUM_INSTALLATION_REF', 'edufy-prod'),

    'runner' => [
        'max_attempts' => (int) env('BILLIUM_RUNNER_MAX_ATTEMPTS', 3),
        'root_deadline_ms' => (int) env('BILLIUM_RUNNER_ROOT_DEADLINE_MS', 30000),
    ],

    'financial_session' => [
        'seal_lock_timeout_ms' => (int) env('BILLIUM_SEAL_LOCK_TIMEOUT_MS', 5000),
    ],

    'idempotency' => [
        'lock_timeout_ms' => (int) env('BILLIUM_IDEMPOTENCY_LOCK_TIMEOUT_MS', 5000),
    ],

    'outbox' => [
        'relay_batch' => (int) env('BILLIUM_OUTBOX_RELAY_BATCH', 100),
        'claim_seconds' => (int) env('BILLIUM_OUTBOX_CLAIM_SECONDS', 60),
        'retention_floor_seconds' => env('BILLIUM_OUTBOX_RETENTION_FLOOR_SECONDS') !== null
            ? (int) env('BILLIUM_OUTBOX_RETENTION_FLOOR_SECONDS')
            : 2592000, // 30 суток минимум до прунинга
        'delivery_backoff_seconds' => (int) env('BILLIUM_OUTBOX_DELIVERY_BACKOFF_SECONDS', 5),
        'delivery_budget' => (int) env('BILLIUM_OUTBOX_DELIVERY_BUDGET', 10),
        // Разделённое maintenance-подключение (роль commerce_maintenance в apps/commerce/config/database.php)
        // для прунинга outbox без расширения прав runtime-роли (Audit B2 #8).
        'maintenance_connection' => env('BILLIUM_OUTBOX_MAINTENANCE_CONNECTION', 'commerce_maintenance'),
    ],

    'feed' => [
        'bootstrap_lease_seconds' => (int) env('BILLIUM_FEED_BOOTSTRAP_LEASE_SECONDS', 60),
        'signing_key' => env('BILLIUM_FEED_SIGNING_KEY'),
    ],

    'inbox' => [
        'retry_backoff_seconds' => (int) env('BILLIUM_INBOX_RETRY_BACKOFF_SECONDS', 5),
        'retry_budget' => (int) env('BILLIUM_INBOX_RETRY_BUDGET', 10),
    ],

    'runtime_role' => [
        // Включает preflight-проверку минимальных привилегий commerce_runtime на объектах commerce.billium_*.
        'preflight' => (bool) env('BILLIUM_RUNTIME_ROLE_PREFLIGHT', true),
    ],

    'ledger' => [
        'refund_reconcile_after_seconds' => (int) env('BILLIUM_REFUND_RECONCILE_AFTER_SECONDS', 3600),
    ],

    'modules' => [
        // Композиция standalone-billium: все 8 модулей активны, HTTP billium-server запрещён.
        'composition' => 'standalone-billium',
        'enabled' => [
            'platform',
            'ledger',
            'usage',
            'rating',
            'schedule',
            'documents',
            'execution',
            'collection',
        ],
    ],

    'usage' => [
        'enabled' => true,
    ],

    'rating' => [
        'enabled' => true,
    ],

    'schedule' => [
        'enabled' => true,
    ],

    'documents' => [
        'enabled' => true,
    ],

    'collection' => [
        'enabled' => true,
    ],

    'execution' => [
        'release_evidence_ref' => env('BILLIUM_RELEASE_EVIDENCE_REF', 'edufy:packs-int:p5.3'),
        'retention_policy_ref' => env('BILLIUM_RETENTION_POLICY_REF', 'edufy:402fz:reporting-year-plus-5y-exclusive-midnight'),
        'outgoing_enabled' => (bool) env('BILLIUM_EXECUTION_OUTGOING_ENABLED', false),
    ],
];

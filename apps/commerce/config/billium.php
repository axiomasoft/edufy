<?php

declare(strict_types=1);

return [

    'connection' => env('BILLIUM_DB_CONNECTION', 'commerce'),

    'schema' => 'commerce',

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
            : 2592000,
        'delivery_backoff_seconds' => (int) env('BILLIUM_OUTBOX_DELIVERY_BACKOFF_SECONDS', 5),
        'delivery_budget' => (int) env('BILLIUM_OUTBOX_DELIVERY_BUDGET', 10),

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
        'preflight' => true,
    ],

    'ledger' => [
        'refund_reconcile_after_seconds' => (int) env('BILLIUM_REFUND_RECONCILE_AFTER_SECONDS', 3600),
    ],

    'modules' => [
        'composition' => 'standalone-billium',
        'enabled' => [
            'platform',
            'ledger',
            'usage',
            'rating',
            'schedule',
            'documents',
            'collection',
            'execution',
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

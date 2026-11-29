<?php

declare(strict_types=1);

use Files\Infrastructure\Vaulter\Satellites\RequireTenantVaulterFeatureMiddleware;
use Vaulter\Documents\Export\HtmlExporter;
use Vaulter\Documents\Export\MarkdownExporter;
use Vaulter\Documents\Models\Comments\NodeComment;
use Vaulter\Documents\Models\Revisions\DocumentRevision;
use Vaulter\Documents\Types\MarkdownDocumentType;
use Vaulter\Documents\Types\RichTextDocumentType;

/**
 * Эталон конфигураций спутников Vaulter для `apps/files/config/<name>.php`.
 *
 * Каждый верхнеуровневый ключ ниже публикуется отдельным файлом:
 * - 'vaulter-documents'           -> `apps/files/config/vaulter-documents.php`
 * - 'vaulter-collaboration'       -> `apps/files/config/vaulter-collaboration.php`
 * - 'vaulter-editor-pro-exchange' -> `apps/files/config/vaulter-editor-pro-exchange.php`
 * - 'vaulter-editor-pro-review'   -> `apps/files/config/vaulter-editor-pro-review.php`
 * - 'vaulter-sheets'              -> `apps/files/config/vaulter-sheets.php`
 * - 'vaulter-ai'                  -> `apps/files/config/vaulter-ai.php`
 * - 'vaulter-ai-documents'        -> `apps/files/config/vaulter-ai-documents.php`
 * - 'vaulter-ai-sheets'           -> `apps/files/config/vaulter-ai-sheets.php`
 * - 'vaulter-ai-laravel-ai'       -> `apps/files/config/vaulter-ai-laravel-ai.php`
 * - 'queue_connections_snippet'   -> дополнения в `apps/files/config/queue.php` (`connections`)
 *
 * Критические инварианты (Audit A2 #37, #38, #41):
 * 1. `vaulter-ai.database.connection === vaulter.database.connection` (проверяется boot guard'ом
 *    `AiDocumentsSchema::assertSameConnectionAsCore()`).
 * 2. `vaulter-collaboration.hub.jwt_keys` (HS256, >= 32 байта) СТРОГО отличается от `hub.webhook_secret`;
 *    `token_ttl <= 300`; `strict_profile = true` включается после 8-файлового upstream-фикса
 *    (вкл. `StrictRoomSchema.php`, `CollaborationSchema.php`, `RoomOwnership.php`, `CommandJournal.php`,
 *    `CommandActor.php`, `CollaborationHub.php`, `HubCommandController.php`, `collaboration-agent.sql`).
 * 3. `vaulter-editor-pro-exchange.formats = ['docx']` — PDF и ЭП НЕ входят в Editor Pro (PDF-рендер
 *    остаётся в `EdufyDocumentRenderer`). НЕ существует типа документа `vaulter/editor-pro` — review и
 *    exchange работают с `vaulter/rich-text` под runtime-гейтом `vaulter.editor_pro.review`.
 * 4. `@vaulter/editor-pro-docx` CLI упакован ВНУТРИ образа exchange-воркера `files` (Node >= 26.13.1 +
 *    `libatomic1` + собранный `dist/cli.js`), так как `NodeDocxExchangeRuntime.php:232` вызывает
 *    локальный `Symfony\Component\Process\Process`.
 * 5. `vaulter-sheets.exchange.formats` — строго PHP `list<string>` (парсится `explode(',', ...)`),
 *    а НЕ сырая строка! Для realtime используется отдельный WS-сайдкар `@vaulter/sheets-realtime`
 *    на порту `3101` (протокол `univer-sheets` через `WorkbookRoomDriver`), декорируемый ОТДЕЛЬНО от `yjs`!
 * 6. В `apps/files/config/vaulter-ai.php` защищены ОБЕ HTTP-границы: и `middleware` (API), и
 *    `workspace_middleware` (workspace web).
 * 7. Очереди `apps/files/service.json` `processes.worker.queues` = `["files", "sheets-exchange",
 *    "vaulter-exchange", "office-agent"]`, согласованы с `apps/files/config/queue.php`.
 */
return [
    'vaulter-documents' => [
        // Типы документов ядра: только `vaulter/rich-text` и `vaulter/markdown` (+ `vaulter/spreadsheet` из vaulter-sheets).
        // Типа `vaulter/editor-pro` НЕ существует: review и exchange работают поверх `vaulter/rich-text`!
        'types' => [
            RichTextDocumentType::class,
            MarkdownDocumentType::class,
        ],
        'default_type' => 'vaulter/rich-text',
        'collaboration' => [
            'session_ttl' => 300,
        ],
        'content' => [
            'max_size_kb' => 5120,
        ],
        'revisions' => [
            'limit' => 50,
            'checkpoint_interval_seconds' => 300,
        ],
        'comments' => [
            'enabled' => true,
        ],
        'exporters' => [
            HtmlExporter::class,
            MarkdownExporter::class,
        ],
        'tiptap' => [
            // Включено для стабильных анкеров комментариев/предложений (vaulter-editor-pro-review) и AI-правок.
            'block_ids' => true,
            'extra_nodes' => [],
            'extra_marks' => [],
            'extra_attributes' => [],
            'url_attributes' => [],
        ],
        'broadcast' => [
            'channel_prefix' => 'vaulter.documents',
        ],
        'models' => [
            'document_revision' => DocumentRevision::class,
            'node_comment' => NodeComment::class,
        ],
    ],

    'vaulter-collaboration' => [
        'hub' => [
            'url' => env('VAULTER_COLLAB_URL', 'wss://collab.edufy.internal'),
            // Формат: "kid1:secret1_min_32_bytes,kid2:secret2_min_32_bytes" — НИКОГДА не передаётся в hub!
            'jwt_keys' => env('VAULTER_COLLAB_JWT_KEYS'),
            'jwt_active_kid' => env('VAULTER_COLLAB_JWT_ACTIVE_KID', 'edufy-collab-k1'),
            'issuer' => env('VAULTER_COLLAB_ISSUER', 'https://files.edufy.internal'),
            // Отдельный HMAC-секрет для подписанных webhook/control запросов между apps/files и hub.
            'webhook_secret' => env('VAULTER_COLLAB_WEBHOOK_SECRET'),
            'token_ttl' => 300, // Жёсткий верхний предел <= 300s
            'clock_skew' => 15,
            'timestamp_tolerance' => 300,
        ],
        'control' => [
            // Мгновенный отзыв прав по каналу vaulter:collab:control через RedisControlTransport.
            'transport' => env('VAULTER_COLLAB_CONTROL_TRANSPORT', 'redis'),
            'redis' => [
                'connection' => env('VAULTER_COLLAB_CONTROL_REDIS', 'vaulter_collab'),
            ],
            'http' => [
                'urls' => env('VAULTER_COLLAB_CONTROL_URLS', ''),
                'timeout' => 2,
            ],
        ],
        'max_state_bytes' => 16_777_216,
        'mode' => env('VAULTER_COLLAB_MODE', 'durable'),
        // Включается после 8-файлового upstream-фикса (вкл. StrictRoomSchema + CollaborationSchema).
        'strict_profile' => (bool) env('VAULTER_COLLAB_STRICT_PROFILE', true),
        'limits' => [
            'update_bytes' => 1_048_576,
            'request_bytes' => 2_097_152,
        ],
        'compaction' => [
            'trigger_updates' => 500,
            'trigger_bytes' => 1_048_576,
            'trigger_age' => 600,
            'lease_ttl' => 60,
        ],
        'drain' => [
            'restore_deadline' => 10,
            // Обязательно общий распределённый cache store (Redis), НЕ 'array'/'null'!
            'cache_store' => env('VAULTER_COLLAB_DRAIN_CACHE_STORE', 'redis'),
            'max_append_tx' => 5,
        ],
        'retention' => [
            'retired_generation_days' => 7,
        ],
        'schedule' => [
            'collaboration_prune' => 'dailyAt:03:40',
        ],
    ],

    'vaulter-editor-pro-exchange' => [
        // В upstream ExchangeFormat существует ТОЛЬКО case Docx = 'docx' (работает с vaulter/rich-text!).
        'formats' => ['docx'],
        'default_profile' => 'discussions',
        'profiles' => ['standard', 'discussions', 'legacy-discussions', 'revisions', 'strict-ooxml'],
        'max_import_bytes' => 50 * 1024 * 1024,
        'max_export_bytes' => 50 * 1024 * 1024,
        'zip' => [
            'max_entries' => 2_000,
            'max_entry_bytes' => 50 * 1024 * 1024,
            'max_total_bytes' => 150 * 1024 * 1024,
            'max_ratio' => 100,
            'max_rels_bytes' => 256 * 1024,
        ],
        'lease_seconds' => 60,
        'job_retention_seconds' => 7 * 86_400,
        'auto_dispatch' => true,
        // Зарегистрированное соединение в apps/files/config/queue.php -> очередь 'vaulter-exchange'.
        'queue_connection' => env('VAULTER_EXCHANGE_QUEUE_CONNECTION', 'vaulter-exchange'),
        'queue_name' => env('VAULTER_EXCHANGE_QUEUE', 'vaulter-exchange'),
        // @vaulter/editor-pro-docx CLI упакован ВНУТРИ образа exchange-воркера apps/files
        // (Node >= 26.13.1 + libatomic1 + dist/cli.js), т.к. NodeDocxExchangeRuntime.php:232
        // вызывает локальный Symfony\Component\Process\Process!
        'node_binary' => env('VAULTER_DOCX_NODE_BIN', '/usr/local/bin/node'),
        'cli_path' => env('VAULTER_DOCX_CLI_PATH', '/opt/vaulter-runtimes/editor-pro-docx/dist/cli.js'),
        'runtime_timeout_seconds' => 30,
    ],

    'vaulter-editor-pro-review' => [
        'pins' => [
            'enforce_retention' => true,
        ],
        'anchors' => [
            'max_selector_bytes' => 16_384,
            'max_selector_depth' => 16,
            'max_quote_bytes' => 4_096,
        ],
    ],

    'vaulter-sheets' => [
        'prefix' => 'api/vaulter-sheets/v1',
        'inline_snapshot_bytes' => 512 * 1024,
        'max_snapshot_bytes' => (int) env('SHEETS_MAX_SNAPSHOT_BYTES', 32 * 1024 * 1024),
        'max_message_bytes' => (int) env('SHEETS_MAX_MESSAGE_BYTES', 64 * 1024 * 1024),
        'runtime_command' => ['vaulter-sheets-runtime'],
        // HTTP-сайдкар @vaulter/sheets-runtime (Univer OSS 1.5.2, Node >= 26.13.1 + libatomic1, порт 3100 из Dockerfile:26).
        'runtime_url' => env('SHEETS_RUNTIME_URL', 'http://vaulter-sheets-runtime:3100'),
        'runtime_token_file' => env('SHEETS_RUNTIME_TOKEN_FILE', '/run/secrets/vaulter_sheets_runtime_token'),
        'runtime_timeout_seconds' => 25,
        'lease_seconds' => 60,
        'replay_seconds' => 86_400,
        'evidence_seconds' => 86_400,
        'commands' => true,
        // Отдельный WS-сайдкар @vaulter/sheets-realtime (порт по умолчанию 3101 из packages/realtime/Dockerfile:27,
        // протокол `univer-sheets` через WorkbookRoomDriver).
        // КРИТИЧНО (Audit A3 #22): `realtime.url` возвращается НАПРЯМУЮ браузеру из WorkbookRoomDriver::endpoint()
        // и ОБЯЗАН быть публично доступным WSS URL; внутренний HTTP-адрес для healthcheck/control вынесен отдельно!
        'realtime' => [
            'url' => env('SHEETS_REALTIME_PUBLIC_URL', 'wss://sheets-realtime.edufy.local'),
            'internal_url' => env('SHEETS_REALTIME_INTERNAL_URL', 'http://vaulter-sheets-realtime:3101'),
            'owner_token_file' => env('SHEETS_REALTIME_OWNER_TOKEN_FILE', '/run/secrets/vaulter_sheets_realtime_token'),
        ],
        'exchange' => [
            // СТРОГО PHP list<string> (НЕ сырая строка!); защита от CSV formula injection на экспорте/импорте.
            'formats' => array_values(array_filter(array_map(
                static fn (string $v): string => strtolower(trim($v)),
                explode(',', (string) env('SHEETS_EXCHANGE_FORMATS', 'csv,xlsx')),
            ), static fn (string $v): bool => in_array($v, ['csv', 'xlsx'], true))),
            'max_import_bytes' => (int) env('SHEETS_EXCHANGE_MAX_IMPORT_BYTES', 32 * 1024 * 1024),
            'max_export_bytes' => (int) env('SHEETS_EXCHANGE_MAX_EXPORT_BYTES', 32 * 1024 * 1024),
            'keep_seconds' => 7 * 86_400,
            'max_active_per_actor' => (int) env('SHEETS_EXCHANGE_MAX_ACTIVE_PER_ACTOR', 8),
            'lease_seconds' => 60,
            // Зарегистрированное соединение в apps/files/config/queue.php -> очередь 'sheets-exchange'.
            'queue_connection' => env('SHEETS_EXCHANGE_QUEUE_CONNECTION', 'sheets-exchange'),
            'command' => ['vaulter-sheets-exchange'],
        ],
    ],

    'vaulter-ai' => [
        'database' => [
            // ОБЯЗАТЕЛЬНО совпадает с vaulter.database.connection!
            'connection' => env('VAULTER_AI_DB_CONNECTION', env('VAULTER_DB_CONNECTION', env('DB_CONNECTION', 'pgsql'))),
            'table_prefix' => env('VAULTER_AI_TABLE_PREFIX', 'v_'),
        ],
        'route_prefix' => env('VAULTER_AI_ROUTE_PREFIX', 'api/vaulter-ai/v1'),
        // Защита ОБЕИХ HTTP-границ vaulter-ai: API (`middleware`) И workspace web (`workspace_middleware`)!
        'middleware' => [
            'api',
            'edufy.wire.actor',
            RequireTenantVaulterFeatureMiddleware::class.':vaulter.ai.documents,vaulter.ai.sheets',
        ],
        'workspace_prefix' => env('VAULTER_AI_WORKSPACE_PREFIX', 'office'),
        'workspace_middleware' => [
            'web',
            'edufy.wire.actor',
            RequireTenantVaulterFeatureMiddleware::class.':vaulter.ai.documents,vaulter.ai.sheets',
        ],
        'default_profile' => 'documents',
        // Поддерживаемые типы документов: ТОЛЬКО vaulter/rich-text и vaulter/spreadsheet (НЕ бинарные PDF!).
        // Исполнитель `'edufy-controllm'` регистрируется в OfficeRegistry как `EdufyResumableOfficeExecutor`!
        'profiles' => [
            'documents' => [
                'executor' => 'edufy-controllm',
                'provider_connection' => 'edufy_aicore_wire',
                'commands' => ['text.replace_exact@1', 'text.insert_block@1', 'text.delete_block@1'],
                'approval' => 'human',
            ],
            'sheets' => [
                'executor' => 'edufy-controllm',
                'provider_connection' => 'edufy_aicore_wire',
                'commands' => ['sheet.fill_formula@1'],
                'approval' => 'human',
            ],
        ],
        'limits' => [
            'search_default_limit' => 5,
            'search_max_limit' => 50,
            'search_max_candidates' => 500,
            'read_default_limit' => 20,
            'read_max_rows' => 20,
            'read_max_bytes' => 16_384,
            'prepare_max_targets' => 20,
            'read_token_ttl_seconds' => 900,
            'search_page_ttl_seconds' => 900,
            'proposal_ttl_seconds' => 3600,
        ],
        'encryption' => [
            'key_id' => env('VAULTER_AI_KEY_ID', 'edufy-files-ai-k1'),
        ],
        'secret_store' => [
            // Провайдерские API-ключи в apps/files НЕ хранятся: LLM-вызовы идут через EdufyControLlmPort -> apps/ai.
            'default_model' => env('VAULTER_AI_MODEL', 'edufy/office-assistant-v1'),
            'key_version' => (int) env('VAULTER_AI_SECRET_KEY_VERSION', 1),
            'keys' => [],
            'connections' => [],
        ],
        'chat' => [
            'max_tool_calls' => 32,
            'max_output_bytes' => 65_536,
            'max_retries' => 2,
            'retry_backoff_ms' => 100,
            'request_timeout_seconds' => 30,
            // По умолчанию используется PG LISTEN/NOTIFY (требует прямое не-PgBouncer session-pinned соединение
            // к writer); при масштабировании >200 одновременных SSE-стримов подключается Centrifugo >= 6.9.
            'centrifugo' => env('VAULTER_AI_CENTRIFUGO_URL') !== null ? [
                'url' => env('VAULTER_AI_CENTRIFUGO_URL'),
                'api_key' => env('VAULTER_AI_CENTRIFUGO_API_KEY'),
                'token_secret' => env('VAULTER_AI_CENTRIFUGO_TOKEN_SECRET'),
            ] : null,
        ],
    ],

    'vaulter-ai-documents' => [
        'projector_version' => 1,
        'default_tenant_id' => null,
        'default_project_scope' => 'school_workspace',
        'read' => [
            'live_fallback_on_lag' => false,
            'snippet_max_chars' => 140,
            'default_outline_limit' => 20,
        ],
        'projection' => [
            'auto_index' => true,
        ],
    ],

    'vaulter-ai-sheets' => [
        'default_tenant_id' => null,
        'default_project_scope' => 'school_workspace',
    ],

    'vaulter-ai-laravel-ai' => [
        // Совпадает с очередью 'office-agent' в apps/files/service.json processes.worker.queues.
        'queue' => env('VAULTER_AI_AGENT_QUEUE', 'office-agent'),
        'worker_timeout_seconds' => 75,
        'queue_retry_after_seconds' => 100,
        'stop_grace_period_seconds' => 90,
        'tool_timeout_seconds' => 30,
        'tries' => 3,
        'backoff_seconds' => [5, 15, 30],
        'default_model' => env('VAULTER_AI_MODEL', 'edufy/office-assistant-v1'),
        'provider_connections' => [],
    ],

    // Справочный фрагмент для `apps/files/config/queue.php` (`connections`), обеспечивающий
    // реальное разрешение всех `queue_connection` спутников под `processes.worker.queues =
    // ["files", "sheets-exchange", "vaulter-exchange", "office-agent"]`.
    'queue_connections_snippet' => [
        'sheets-exchange' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => 'sheets-exchange',
            'retry_after' => 120,
            'block_for' => null,
            'after_commit' => true,
        ],
        'vaulter-exchange' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => 'vaulter-exchange',
            'retry_after' => 120,
            'block_for' => null,
            'after_commit' => true,
        ],
        'office-agent' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => 'office-agent',
            'retry_after' => 100,
            'block_for' => null,
            'after_commit' => true,
        ],
    ],
];

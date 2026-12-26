<?php

declare(strict_types=1);
use Chatom\Forum\ForumSpaceProvider;
use Illuminate\Database\Eloquent\Model;
use Messenger\Infrastructure\Chatom\ChatomTenantContext;
use Messenger\Infrastructure\Chatom\PrincipalActorProvider;

/**
 * Эталон конфигурации Chatom (90f17f453 + Packman 0.1.2 + Reverb) в apps/community/config/chatom.php (P8.1–P8.2).
 *
 * КРИТИЧНО (Audit B #13):
 * 1. `spaces` — это список FQCN классов, реализующих ChatSpaceProvider (config:cache-safe; ассоциативные массивы запрещены!).
 * 2. `default_space` — FQCN провайдера дефолтного space либо `null` (оставляет встроенный DefaultSpaceProvider).
 * 3. `channel_types` в конфиге принимает ТОЛЬКО массивы определений (ChannelTypeDefinition::fromArray);
 *    классы кастомных типов каналов регистрируются программно через PluginRegistrar::channelType().
 */
return [
    'push' => [
        'delivery_mode' => env('CHATOM_PUSH_DELIVERY_MODE', 'durable'),
        'destination_revisions' => [],
    ],

    'wire' => [
        'app_id' => env('CHATOM_WIRE_APP_ID', 'edufy-community'),
    ],

    'unsafe' => [
        'allow_in_production' => false,
    ],

    'route' => [
        'core_enabled' => false,
        'enabled' => false, // Внешние REST-ручки Chatom выключены; доступ идёт через Messenger/BFF.
        'disabled_groups' => ['chatom.attachments.api'],
        'prefix' => 'api/v1/chatom',
        'middleware' => ['api'],
        'endpoints' => [],
    ],

    'broadcasting' => [
        'max_payload_bytes' => (int) env('CHATOM_BROADCAST_MAX_PAYLOAD_BYTES', 8192),
    ],

    'actors' => [
        'providers' => [
            PrincipalActorProvider::class,
        ],
        'user_model' => Model::class,
    ],

    'table_names' => [],
    'models' => [],

    'ids' => [
        'default' => 'uuid7',
    ],

    'drivers' => [
        'broadcast' => env('CHATOM_BROADCAST', 'echo'),   // Laravel Broadcasting -> Reverb (community-realtime)
        'storage' => 'null',                              // Бинарники хранятся только в Files/Vaulter (edufy.file-ref)
        'push' => 'null',
        'search' => 'null',
        'presence' => env('CHATOM_PRESENCE', 'redis'),
    ],

    'presence' => [
        'heartbeat_ttl' => 30,
        'typing_ttl' => 5,
    ],

    'pagination' => [
        'default_limit' => 50,
        'max_limit' => 100,
    ],

    // Список ChatSpaceProvider FQCN (выживает после `php artisan config:cache`).
    'spaces' => [
        ForumSpaceProvider::class,
    ],

    // null сохраняет встроенный default space (таблицы chatom_*).
    'default_space' => null,

    'migrations' => [
        'path' => null,
    ],

    'extra_data' => [
        'enabled' => true,
    ],

    'messages' => [
        'unsafe_unbounded' => false,
        'max_length' => 4000,
        'max_nodes' => 5000,
        'max_content_bytes' => 65536,
        'max_depth' => 64,
    ],

    'content_filters' => [
        'blocklist' => [],
    ],

    // Только массивы ChannelTypeDefinition::fromArray (не FQCN!).
    'channel_types' => [
        'edufy_announcement' => [
            'typing_events' => false,
            'read_events' => true,
            'reactions' => true,
            'threads' => false,
            'attachments' => true,
            'grants' => [
                'owner' => ['send_message', 'edit_own_message', 'delete_any_message', 'update_channel', 'pin_message'],
                'moderator' => ['send_message', 'delete_any_message', 'pin_message'],
                'member' => ['add_reaction'],
            ],
        ],
    ],

    'plugins' => [
        'disabled' => [],
    ],

    'operations' => [
        'signal_recorder' => null,
        'audit_recorder' => null,
    ],

    'audit' => [
        'enabled' => true,
        'destination' => 'core.database',
    ],

    'search_projection' => [
        'destination' => null,
        'generation' => 1,
    ],

    'tenancy' => [
        'context' => ChatomTenantContext::class,
    ],

    'http' => [
        'space_selector' => null,
    ],
];

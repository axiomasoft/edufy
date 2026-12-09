<?php

declare(strict_types=1);

return [
    'prefix' => 'api/vaulter-sheets/v1',
    'inline_snapshot_bytes' => 512 * 1024,
    'max_snapshot_bytes' => env('SHEETS_MAX_SNAPSHOT_BYTES', 32 * 1024 * 1024),
    'max_message_bytes' => env('SHEETS_MAX_MESSAGE_BYTES', 64 * 1024 * 1024),
    'runtime_command' => ['vaulter-sheets-runtime'],
    'runtime_url' => env('SHEETS_RUNTIME_URL', 'http://vaulter-sheets-runtime:3100'),
    'runtime_token_file' => env('SHEETS_RUNTIME_TOKEN_FILE'),
    'runtime_timeout_seconds' => 25,
    'lease_seconds' => 60,
    'replay_seconds' => 86_400,
    'evidence_seconds' => 86_400,
    'commands' => true,
    'realtime' => [
        'url' => env('SHEETS_REALTIME_PUBLIC_URL', 'wss://sheets-realtime.edufy.local'),
        'internal_url' => env('SHEETS_REALTIME_INTERNAL_URL', 'http://vaulter-sheets-realtime:3101'),
        'owner_token_file' => env('SHEETS_REALTIME_OWNER_TOKEN_FILE'),
    ],
    'locale' => 'ruRU',
    'exchange' => [
        'formats' => array_values(array_intersect(
            array_map(static fn (string $value): string => strtolower(trim($value)), explode(',', (string) env('SHEETS_EXCHANGE_FORMATS', 'csv,xlsx'))),
            ['csv', 'xlsx'],
        )),
        'max_bytes' => env('SHEETS_EXCHANGE_MAX_BYTES'),
        'max_import_bytes' => env('SHEETS_EXCHANGE_MAX_IMPORT_BYTES'),
        'max_export_bytes' => env('SHEETS_EXCHANGE_MAX_EXPORT_BYTES'),
        'keep_seconds' => 7 * 86_400,
        // Unfinished (queued or running) exchanges one actor may have in a project scope.
        'max_active_per_actor' => (int) env('SHEETS_EXCHANGE_MAX_ACTIVE_PER_ACTOR', 8),
        'lease_seconds' => 60,
        'queue_connection' => env('SHEETS_EXCHANGE_QUEUE_CONNECTION', 'sheets-exchange'),
        'command' => ['vaulter-sheets-exchange'],
    ],
];

<?php

declare(strict_types=1);

$connection = config('broadcasting.connections.reverb');
$origins = array_values(array_unique(array_filter(
    array_map('trim', explode(',', (string) env('REVERB_ALLOWED_ORIGINS', ''))),
    // Reverb matches the Origin hostname. Only admit explicitly configured hostnames.
    static fn (string $origin): bool => filter_var($origin, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false,
)));

$hasApp = isset($connection['app_id'], $connection['key'], $connection['secret'])
    && preg_match('/\A[A-Za-z0-9_-]+\z/', $connection['app_id']) === 1
    && preg_match('/\A[A-Za-z0-9_-]+\z/', $connection['key']) === 1;
if (getenv('EDUFY_PROCESS_ROLE') === 'realtime' && (! $hasApp || $origins === [])) {
    throw new RuntimeException('Community realtime requires mounted Reverb credentials and an explicit origin allowlist.');
}

return [
    'default' => 'reverb',
    'wire_callers' => [
        'notifications' => env('COMMUNITY_NOTIFICATIONS_REALTIME_CREDENTIAL_SHA256'),
        'student' => env('COMMUNITY_STUDENT_REALTIME_CREDENTIAL_SHA256'),
        'admin' => env('COMMUNITY_ADMIN_REALTIME_CREDENTIAL_SHA256'),
    ],
    'servers' => [
        'reverb' => [
            'host' => '0.0.0.0',
            'port' => 8081,
            'hostname' => env('REVERB_SERVER_HOSTNAME'),
            'options' => ['tls' => []],
            'max_request_size' => 32768,
            'scaling' => [
                'enabled' => env('REVERB_SCALING_ENABLED', true),
                'channel' => env('REVERB_SCALING_CHANNEL', 'edufy.community.reverb'),
                'server' => [
                    'url' => env('REDIS_URL'),
                    'host' => env('REDIS_HOST', '127.0.0.1'),
                    'port' => env('REDIS_PORT', 6379),
                    'username' => env('REDIS_USERNAME'),
                    'password' => env('REDIS_PASSWORD'),
                    'database' => env('REDIS_DB', 0),
                    'timeout' => 5,
                ],
            ],
            'pulse_ingest_interval' => 15,
            'telescope_ingest_interval' => 15,
        ],
    ],
    'apps' => [
        'provider' => 'config',
        'apps' => $hasApp ? [[
            'app_id' => $connection['app_id'],
            'key' => $connection['key'],
            'secret' => $connection['secret'],
            'options' => $connection['options'],
            'allowed_origins' => $origins,
            'ping_interval' => 60,
            'activity_timeout' => 30,
            'max_message_size' => 8192,
            'accept_client_events_from' => 'none',
        ]] : [],
    ],
];

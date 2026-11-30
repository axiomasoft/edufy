<?php

declare(strict_types=1);

use Edufy\Runtime\FileSecrets;

$credentials = [];
if (getenv('EDUFY_RUNTIME_SECRET_FILES') === '1') {
    // Clear inherited values before reloading the mounted credentials. A missing file entry must fail closed.
    $names = [
        'app_id' => 'COMMUNITY_REVERB_APP_ID_CREDENTIAL',
        'key' => 'COMMUNITY_REVERB_APP_KEY_CREDENTIAL',
        'secret' => 'COMMUNITY_REVERB_APP_SECRET_CREDENTIAL',
    ];
    foreach ($names as $name) {
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }
    FileSecrets::load();
    foreach ($names as $field => $name) {
        $credentials[$field] = getenv($name) ?: null;
    }
}

$scheme = env('REVERB_SCHEME', 'https');

return [
    'default' => env('BROADCAST_CONNECTION', 'reverb'),
    'connections' => [
        'reverb' => [
            'driver' => 'reverb',
            'app_id' => $credentials['app_id'] ?? null,
            'key' => $credentials['key'] ?? null,
            'secret' => $credentials['secret'] ?? null,
            'options' => [
                'host' => env('REVERB_HOST', 'community-realtime'),
                'port' => (int) env('REVERB_PORT', $scheme === 'https' ? 443 : 8081),
                'scheme' => $scheme,
                'useTLS' => $scheme === 'https',
                'timeout' => 5,
            ],
            'client_options' => ['connect_timeout' => 2, 'timeout' => 5],
        ],
        'null' => ['driver' => 'null'],
    ],
];

<?php

declare(strict_types=1);

// Local/testing protocol opt-in only. No owner grants or production/staging approval are implied.
// All three values are separate from NOTIFICATIONS_PLATFORM_URL / NOTIFICATIONS_PLATFORM_CREDENTIAL.
return [
    'enabled' => env('NOTIFICATIONS_PLATFORM_ACK_DIRECTORY_ENABLED', false),
    'url' => env('NOTIFICATIONS_PLATFORM_ACK_DIRECTORY_URL'),
    'credential' => [
        'caller' => 'notifications',
        'owner' => 'platform',
        'secret' => env('NOTIFICATIONS_PLATFORM_ACK_DIRECTORY_CREDENTIAL'),
        'operations' => ['platform.lifecycle_school_directory.read'],
    ],
];

<?php

declare(strict_types=1);

// Local/testing protocol opt-in only. No owner grants or production/staging approval are implied.
// Separate from the legacy GOVERNMENT_PLATFORM_URL / GOVERNMENT_PLATFORM_CREDENTIAL binding.
return [
    'enabled' => env('GOVERNMENT_PLATFORM_ACK_DIRECTORY_ENABLED', false),
    'url' => env('GOVERNMENT_PLATFORM_ACK_DIRECTORY_URL'),
    'credential' => [
        'caller' => 'government',
        'owner' => 'platform',
        'secret' => env('GOVERNMENT_PLATFORM_ACK_DIRECTORY_CREDENTIAL'),
        'operations' => ['platform.lifecycle_school_directory.read'],
    ],
];

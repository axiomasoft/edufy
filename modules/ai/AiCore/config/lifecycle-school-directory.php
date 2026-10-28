<?php

declare(strict_types=1);

// Local/testing protocol opt-in only. No owner grants or production/staging approval are implied.
// All three values are separate from the legacy AI_PLATFORM_URL / AI_PLATFORM_CREDENTIAL binding.
return [
    'enabled' => env('AI_PLATFORM_ACK_DIRECTORY_ENABLED', false),
    'url' => env('AI_PLATFORM_ACK_DIRECTORY_URL'),
    'credential' => [
        'caller' => 'ai',
        'owner' => 'platform',
        'secret' => env('AI_PLATFORM_ACK_DIRECTORY_CREDENTIAL'),
        'operations' => ['platform.lifecycle_school_directory.read'],
    ],
];

<?php

declare(strict_types=1);

// Local/testing protocol opt-in only. No owner grants or production/staging approval are implied.
// All three values are separate from the legacy SCHOOL_PLATFORM_URL / SCHOOL_PLATFORM_CREDENTIAL binding.
return [
    'enabled' => env('SCHOOL_PLATFORM_ACK_DIRECTORY_ENABLED', false),
    'url' => env('SCHOOL_PLATFORM_ACK_DIRECTORY_URL'),
    'credential' => [
        'caller' => 'school',
        'owner' => 'platform',
        'secret' => env('SCHOOL_PLATFORM_ACK_DIRECTORY_CREDENTIAL'),
        'operations' => ['platform.lifecycle_school_directory.read'],
    ],
];

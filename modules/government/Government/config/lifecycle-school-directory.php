<?php

declare(strict_types=1);

// ACK reads are the default protocol. The dedicated credential grants only the ACK read.
return [
    'enabled' => env('GOVERNMENT_PLATFORM_ACK_DIRECTORY_ENABLED', true),
    'url' => env('GOVERNMENT_PLATFORM_ACK_DIRECTORY_URL', env('GOVERNMENT_PLATFORM_URL')),
    'credential' => [
        'caller' => 'government',
        'owner' => 'platform',
        'secret' => env('GOVERNMENT_PLATFORM_ACK_DIRECTORY_CREDENTIAL'),
        'operations' => ['platform.lifecycle_school_directory.read'],
    ],
];

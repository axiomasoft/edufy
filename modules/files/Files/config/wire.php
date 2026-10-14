<?php

declare(strict_types=1);

return [
    'credentials' => [],
    'owners' => [
        'school' => ['base_url' => env('FILES_WIRE_SCHOOL_URL', ''), 'credential' => env('FILES_WIRE_SCHOOL_CREDENTIAL', '')],
        'academy' => ['base_url' => env('FILES_WIRE_ACADEMY_URL', ''), 'credential' => env('FILES_WIRE_ACADEMY_CREDENTIAL', '')],
        'content' => ['base_url' => env('FILES_WIRE_CONTENT_URL', ''), 'credential' => env('FILES_WIRE_CONTENT_CREDENTIAL', '')],
        'identity' => ['base_url' => env('FILES_WIRE_IDENTITY_URL', ''), 'credential' => env('FILES_WIRE_IDENTITY_CREDENTIAL', '')],
        'government' => ['base_url' => env('FILES_WIRE_GOVERNMENT_URL', ''), 'credential' => env('FILES_WIRE_GOVERNMENT_CREDENTIAL', '')],
    ],
];

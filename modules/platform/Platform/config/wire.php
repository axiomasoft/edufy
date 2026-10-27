<?php

declare(strict_types=1);

return [
    'credentials' => [],
    // caller service => allowed scope types; transport authentication alone grants no inventory access.
    'tenant_directory_machine_grants' => [],
    // ACK read only: caller service => ['school']; never authorizes platform.tenants.read.
    'lifecycle_school_directory_machine_grants' => [],
    // caller => exact Wire operation => canonical school UUID => explicit policy keys. No wildcard grants.
    // Custody only; no completion, provider execution or deletion authority.
    'policy_intent_machine_grants' => [],
    'tenant_owners' => [
        'school' => ['url' => env('PLATFORM_SCHOOL_URL'), 'credential' => env('PLATFORM_SCHOOL_CREDENTIAL')],
        'government' => ['url' => env('PLATFORM_GOVERNMENT_URL'), 'credential' => env('PLATFORM_GOVERNMENT_CREDENTIAL')],
    ],
];

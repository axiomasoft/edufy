<?php

declare(strict_types=1);

// Deployment supplies hashes only. These credentials cannot call inventory or lifecycle commands.
$ackCredentials = [];
$ackGrants = [];
foreach (['ai', 'school', 'government', 'notifications', 'community'] as $caller) {
    $hash = env('PLATFORM_'.strtoupper($caller).'_ACK_DIRECTORY_CREDENTIAL_SHA256');
    if (is_string($hash) && preg_match('/\A[0-9a-f]{64}\z/', $hash) === 1) {
        $ackCredentials[] = ['caller' => $caller, 'sha256' => $hash,
            'operations' => ['platform.lifecycle_school_directory.read']];
        $ackGrants[$caller] = ['school'];
    }
}

return [
    'credentials' => $ackCredentials,
    // caller service => allowed scope types; transport authentication alone grants no inventory access.
    'tenant_directory_machine_grants' => [],
    // ACK read only: caller service => ['school']; never authorizes platform.tenants.read.
    'lifecycle_school_directory_machine_grants' => $ackGrants,
    // caller => exact Wire operation => canonical school UUID => explicit policy keys. No wildcard grants.
    // Custody only; no completion, provider execution or deletion authority.
    'policy_intent_machine_grants' => [],
    'tenant_owners' => [
        'school' => ['url' => env('PLATFORM_SCHOOL_URL'), 'credential' => env('PLATFORM_SCHOOL_CREDENTIAL')],
        'government' => ['url' => env('PLATFORM_GOVERNMENT_URL'), 'credential' => env('PLATFORM_GOVERNMENT_CREDENTIAL')],
    ],
];

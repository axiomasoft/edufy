<?php

declare(strict_types=1);

// Caller credentials of the government wire boundary (sha256 hashes only; values come from the deployment).
$credentials = [];
foreach ([
    'school' => [env('GOVERNMENT_SCHOOL_CREDENTIAL_SHA256'), 'government.territories.read'],
    'ai' => [env('GOVERNMENT_AI_CREDENTIAL_SHA256'), 'government.jurisdictions.read'],
] as $caller => [$hash, $operation]) {
    if (is_string($hash) && preg_match('/\A[0-9a-f]{64}\z/', $hash) === 1) {
        $credentials[] = ['caller' => $caller, 'sha256' => $hash, 'operations' => [$operation]];
    }
}

return [
    'credentials' => $credentials,
    // Explicit machine authority in addition to the service credential's operation allowlist.
    'tenant_directory_machine_grants' => [],
];

<?php

declare(strict_types=1);

// Caller credentials of the government wire boundary (sha256 hashes only; values come from the deployment).
$schoolHash = env('GOVERNMENT_SCHOOL_CREDENTIAL_SHA256');

return [
    'credentials' => is_string($schoolHash) && preg_match('/\A[0-9a-f]{64}\z/', $schoolHash) === 1
        ? [['caller' => 'school', 'sha256' => $schoolHash, 'operations' => ['government.territories.read']]]
        : [],
    // Explicit machine authority in addition to the service credential's operation allowlist.
    'tenant_directory_machine_grants' => [],
];

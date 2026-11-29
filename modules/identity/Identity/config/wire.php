<?php

declare(strict_types=1);

$schoolHash = env('IDENTITY_SCHOOL_CREDENTIAL_SHA256');

return [
    'credentials' => is_string($schoolHash) && preg_match('/\A[0-9a-f]{64}\z/', $schoolHash) === 1
        ? [['caller' => 'school', 'sha256' => $schoolHash, 'operations' => ['identity.global_grants.evaluate']]]
        : [],
];

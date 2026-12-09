<?php

declare(strict_types=1);

use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;

return [
    'connection' => 'commerce',
    'space_id' => env('TARIFFLER_SPACE_ID', '01920000-0000-7000-8000-000000000001'),
    'authority' => [
        'verifier' => EdufyAuthorityVerifier::class,
        'require_proof_for_read' => true,
        'max_staleness_seconds' => 60,
    ],
    'source_verification_keys' => env('AI_USAGE_WINDOW_VERIFICATION_CREDENTIAL', '{}'),
    'cutover' => [
        'default_mode' => 'legacy',
    ],
];

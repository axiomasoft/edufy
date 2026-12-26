<?php

declare(strict_types=1);

namespace App\Workspace;

use SensitiveParameter;

/**
 * Verified audience-bound proof held in the Student BFF session for the 'ai' audience.
 * Never serialized into browser JSON, HTML, logs or localStorage.
 */
final readonly class StudentActorProof
{
    public function __construct(
        public string $audience,
        #[SensitiveParameter]
        public string $credential,
        public string $expiresAt,
        public string $cookieHash,
        public ?string $accountId = null,
    ) {}
}

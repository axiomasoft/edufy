<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Lifecycle\ConsentCascadeAuthorityPort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailableConsentCascadeAuthority implements ConsentCascadeAuthorityPort
{
    public function verifyConsentCeilingAndHolds(
        string $studentId,
        ?string $schoolId,
        int $revocationRevision,
    ): array {
        throw new CapabilityUnavailable(
            'ai.lifecycle.consent_cascade_authority',
            'identity',
            'ld4_consent_cascade_authority_unavailable',
        );
    }
}

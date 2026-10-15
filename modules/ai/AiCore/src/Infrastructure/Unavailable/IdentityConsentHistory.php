<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Identity\ConsentHistory;
use Edufy\Runtime\CapabilityUnavailable;

/** History reads refuse before IO when the Identity client is not configured. */
final class IdentityConsentHistory implements ConsentHistory
{
    public function revocations(string $studentId, string $type, ?string $schoolId): array
    {
        throw new CapabilityUnavailable('ai.identity.consent_history.revocations', 'identity', 'identity_wire_not_configured');
    }
}

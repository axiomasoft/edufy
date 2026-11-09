<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Identity;

use AiCore\Application\Ports\Identity\ConsentHistory;

/** Revocation episodes over identity.consent.read (granted=false records only). */
final readonly class HttpConsentHistory implements ConsentHistory
{
    public function __construct(private IdentityConsents $consents) {}

    public function revocations(string $studentId, string $type, ?string $schoolId): array
    {
        return $this->consents->read($studentId, $type, $schoolId, 'consent_history.revocations')['revocations'];
    }
}

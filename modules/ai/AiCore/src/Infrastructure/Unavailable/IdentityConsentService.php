<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Identity\ConsentRecord;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use Edufy\Runtime\CapabilityUnavailable;

/** Consent reads fail before IO without Identity configuration. */
final class IdentityConsentService implements ConsentService
{
    public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord
    {
        throw new CapabilityUnavailable('ai.identity.consent_service.current', 'identity', 'identity_wire_not_configured');
    }

    public function currentScoped(string $studentId, string $type, string $scopeType, string $scopeId): ?ConsentRecord
    {
        throw new CapabilityUnavailable('ai.identity.consent_service.currentScoped', 'identity', 'identity_wire_not_configured');
    }

    public function isGranted(string $studentId, string $type, ?string $schoolId = null): bool
    {
        throw new CapabilityUnavailable('ai.identity.consent_service.isGranted', 'identity', 'identity_wire_not_configured');
    }
}

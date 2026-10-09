<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Identity\ConsentRecord;
use AiCore\Application\Ports\Identity\ConsentRequest;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.4: identity capability is not available in the ai service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityConsentService implements ConsentService
{
    public function grant(ConsentRequest $request): ConsentRecord
    {
        throw new CapabilityUnavailable('ai.identity.consent_service.grant', 'identity', 'pending:B2.1');
    }

    public function revoke(ConsentRequest $request): ConsentRecord
    {
        throw new CapabilityUnavailable('ai.identity.consent_service.revoke', 'identity', 'pending:B2.1');
    }

    public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord
    {
        throw new CapabilityUnavailable('ai.identity.consent_service.current', 'identity', 'pending:B2.1');
    }

    public function currentScoped(string $studentId, string $type, string $scopeType, string $scopeId): ?ConsentRecord
    {
        throw new CapabilityUnavailable('ai.identity.consent_service.currentScoped', 'identity', 'pending:B2.1');
    }

    public function isGranted(string $studentId, string $type, ?string $schoolId = null): bool
    {
        throw new CapabilityUnavailable('ai.identity.consent_service.isGranted', 'identity', 'pending:B2.1');
    }
}

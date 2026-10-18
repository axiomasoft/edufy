<?php

declare(strict_types=1);

namespace Social\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Social\Application\Ports\Identity\ConsentRecord;
use Social\Application\Ports\Identity\ConsentRequest;
use Social\Application\Ports\Identity\ConsentScope;
use Social\Application\Ports\Identity\ConsentService;

/** A2.5: identity capability is not available in the community service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityConsentService implements ConsentService
{
    public function grant(ConsentRequest $request): ConsentRecord
    {
        throw new CapabilityUnavailable('community.identity.consent_service.grant', 'identity', 'pending:community.identity.consent_service.grant');
    }

    public function revoke(ConsentRequest $request): ConsentRecord
    {
        throw new CapabilityUnavailable('community.identity.consent_service.revoke', 'identity', 'pending:community.identity.consent_service.revoke');
    }

    public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord
    {
        throw new CapabilityUnavailable('community.identity.consent_service.current', 'identity', 'pending:community.identity.consent_service.current');
    }

    public function currentScoped(string $studentId, string $type, string $scopeType, string $scopeId): ?ConsentRecord
    {
        throw new CapabilityUnavailable('community.identity.consent_service.currentScoped', 'identity', 'pending:community.identity.consent_service.currentScoped');
    }

    public function isGranted(string $studentId, string $type, ?string $schoolId = null): bool
    {
        throw new CapabilityUnavailable('community.identity.consent_service.isGranted', 'identity', 'pending:community.identity.consent_service.isGranted');
    }
}

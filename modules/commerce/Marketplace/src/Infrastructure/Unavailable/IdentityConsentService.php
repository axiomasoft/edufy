<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Identity\ConsentRecord;
use Marketplace\Application\Ports\Identity\ConsentRequest;
use Marketplace\Application\Ports\Identity\ConsentScope;
use Marketplace\Application\Ports\Identity\ConsentService;

/** A2.4: identity capability is not available in the commerce service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityConsentService implements ConsentService
{
    public function grant(ConsentRequest $request): ConsentRecord
    {
        throw new CapabilityUnavailable('commerce.identity.consent_service.grant', 'identity', 'pending:commerce.identity.consent_service.grant');
    }

    public function revoke(ConsentRequest $request): ConsentRecord
    {
        throw new CapabilityUnavailable('commerce.identity.consent_service.revoke', 'identity', 'pending:commerce.identity.consent_service.revoke');
    }

    public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord
    {
        throw new CapabilityUnavailable('commerce.identity.consent_service.current', 'identity', 'pending:commerce.identity.consent_service.current');
    }

    public function currentScoped(string $studentId, string $type, string $scopeType, string $scopeId): ?ConsentRecord
    {
        throw new CapabilityUnavailable('commerce.identity.consent_service.currentScoped', 'identity', 'pending:commerce.identity.consent_service.currentScoped');
    }

    public function isGranted(string $studentId, string $type, ?string $schoolId = null): bool
    {
        throw new CapabilityUnavailable('commerce.identity.consent_service.isGranted', 'identity', 'pending:commerce.identity.consent_service.isGranted');
    }
}

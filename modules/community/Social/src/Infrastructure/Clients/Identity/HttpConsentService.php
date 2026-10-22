<?php

declare(strict_types=1);

namespace Social\Infrastructure\Clients\Identity;

use Social\Application\Ports\Identity\ConsentRecord;
use Social\Application\Ports\Identity\ConsentScope;
use Social\Application\Ports\Identity\ConsentService;

/** Current consent over identity.consent.read; a platform scope reads without a school. */
final readonly class HttpConsentService implements ConsentService
{
    public function __construct(private IdentityConsents $consents) {}

    public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord
    {
        return $this->consents->read($studentId, $type, $scope === ConsentScope::School ? $schoolId : null, 'consent_service.current')['current'];
    }
}

<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Identity;

use AiCore\Application\Ports\Identity\ConsentRecord;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;

/** Current consent over identity.consent.read; scope and school must agree. */
final readonly class HttpConsentService implements ConsentService
{
    public function __construct(private IdentityConsents $consents) {}

    public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord
    {
        if ($scope !== ($schoolId === null ? ConsentScope::Platform : ConsentScope::School)) {
            throw new \InvalidArgumentException('Consent scope and school must agree.');
        }

        return $this->consents->read($studentId, $type, $schoolId, 'consent_service.current')['current'];
    }

    public function isGranted(string $studentId, string $type, ?string $schoolId = null): bool
    {
        return $this->consents->read($studentId, $type, $schoolId, 'consent_service.is_granted')['current']?->granted === true;
    }
}

<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Contracts\SchoolProcessAuthorityPort;

final readonly class UnavailableSchoolProcessAuthorityPort implements SchoolProcessAuthorityPort
{
    public function authorizeProcessAction(
        string $actorId,
        string $schoolId,
        string $processKind,
        string $action,
        array $scope,
        array $credentialEnvelope = [],
    ): array {
        throw new CapabilityUnavailable(
            'school.process.authority',
            'school',
            'school_process_authority_unavailable',
        );
    }

    public function authorizeRecipientVisibility(
        string $recipientId,
        string $studentId,
        string $schoolId,
        string $purpose,
    ): array {
        throw new CapabilityUnavailable(
            'school.process.visibility',
            'school',
            'school_process_recipient_visibility_unavailable',
        );
    }
}

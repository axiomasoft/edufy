<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Contracts\ParentProgressVisibilityPort;

final readonly class UnavailableParentProgressVisibility implements ParentProgressVisibilityPort
{
    public function authorizeParentProgressScope(
        string $guardianId,
        string $childId,
        string $schoolId,
        string $purpose = 'school.parent_progress.read',
    ): array {
        throw new CapabilityUnavailable(
            'school.parent_progress.visibility',
            'school',
            'guardian_child_purpose_visibility_protocol_unavailable',
        );
    }
}

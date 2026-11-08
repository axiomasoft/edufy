<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\ParentProgress\GuardianProgressAuthorityPort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailableGuardianProgressAuthority implements GuardianProgressAuthorityPort
{
    public function authorizeGuardianProgressRead(
        string $guardianId,
        string $childId,
        string $schoolId,
        string $purpose = 'ai.parent_progress.read',
    ): array {
        throw new CapabilityUnavailable(
            'ai.parent_progress.guardian_authority',
            'identity',
            'guardian_child_purpose_visibility_protocol_unavailable',
        );
    }
}

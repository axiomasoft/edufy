<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Usage\SchoolAiUsageReadAuthorityDecision;
use AiCore\Contracts\Usage\SchoolAiUsageReadAuthorityPort;
use Edufy\Runtime\CapabilityUnavailable;

/**
 * Fail-closed default stub for external azguard school AI usage read authority.
 */
final class UnavailableSchoolAiUsageReadAuthority implements SchoolAiUsageReadAuthorityPort
{
    public function authorizeSchoolPeriodRead(
        string $callerService,
        ?string $actorCredential,
        string $schoolId,
        string $fromUtc,
        string $toUtc,
        string $purpose = 'ai.school_usage.read',
    ): SchoolAiUsageReadAuthorityDecision {
        throw new CapabilityUnavailable(
            'ai.usage.school_read_authority.authorizeSchoolPeriodRead',
            'identity',
            'azguard_integration_pending',
        );
    }
}

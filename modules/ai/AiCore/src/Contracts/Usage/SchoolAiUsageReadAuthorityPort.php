<?php

declare(strict_types=1);

namespace AiCore\Contracts\Usage;

/**
 * Stub port boundary for external azguard permission/authority evaluation on school/period AI usage reads (I22 M4).
 *
 * Production binds UnavailableSchoolAiUsageReadAuthority until external azguard integration is wired.
 */
interface SchoolAiUsageReadAuthorityPort
{
    public function authorizeSchoolPeriodRead(
        string $callerService,
        ?string $actorCredential,
        string $schoolId,
        string $fromUtc,
        string $toUtc,
        string $purpose = 'ai.school_usage.read',
    ): SchoolAiUsageReadAuthorityDecision;
}

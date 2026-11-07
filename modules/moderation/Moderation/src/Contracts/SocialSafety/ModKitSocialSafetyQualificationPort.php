<?php

declare(strict_types=1);

namespace Moderation\Contracts\SocialSafety;

interface ModKitSocialSafetyQualificationPort
{
    public function evaluateSocialSafetyAndCrisisResilience(
        string $schoolId,
        string $targetRef,
        string $targetType,
        string $reportReason,
        bool $isCrisisSignal,
        bool $aiAvailable,
        bool $commerceAvailable,
    ): ModKitSocialSafetyDecision;

    public function applyPostPublicationSafetyCascade(
        string $schoolId,
        string $targetRef,
        string $revokeTrigger,
        int $sanctionRevision,
    ): ModKitSocialSafetyDecision;
}

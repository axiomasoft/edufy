<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Contracts\SocialSafety\ModKitSocialSafetyDecision;
use Moderation\Contracts\SocialSafety\ModKitSocialSafetyQualificationPort;

final class UnavailableModKitSocialSafetyQualification implements ModKitSocialSafetyQualificationPort
{
    public function evaluateSocialSafetyAndCrisisResilience(
        string $schoolId,
        string $targetRef,
        string $targetType,
        string $reportReason,
        bool $isCrisisSignal,
        bool $aiAvailable,
        bool $commerceAvailable,
    ): ModKitSocialSafetyDecision {
        throw new CapabilityUnavailable('moderation.social_safety.modkit_qualification', 'moderation', 'qualified_sockit_modkit_capability_not_configured');
    }

    public function applyPostPublicationSafetyCascade(
        string $schoolId,
        string $targetRef,
        string $revokeTrigger,
        int $sanctionRevision,
    ): ModKitSocialSafetyDecision {
        throw new CapabilityUnavailable('moderation.social_safety.modkit_qualification', 'moderation', 'qualified_sockit_modkit_capability_not_configured');
    }
}

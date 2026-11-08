<?php

declare(strict_types=1);

namespace Social\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use Social\Contracts\Qualification\SocialConformanceDecision;
use Social\Contracts\Qualification\SocialPrivacyCascadePort;

final class UnavailableSocialPrivacyCascade implements SocialPrivacyCascadePort
{
    public function cascadePrivacyOrModerationRevoke(
        string $schoolId,
        string $subjectId,
        string $postRef,
        string $cascadeTrigger,
        int $sourceRevision,
        bool $underRetentionHold = false,
    ): SocialConformanceDecision {
        throw new CapabilityUnavailable('community.social.privacy_cascade', 'community', 'qualified_sockit_modkit_privacy_cascade_not_configured');
    }
}

<?php

declare(strict_types=1);

namespace Social\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use Social\Contracts\Qualification\SocialConformanceDecision;
use Social\Contracts\Qualification\SocKitFoundationQualificationPort;

final class UnavailableSocKitFoundationQualification implements SocKitFoundationQualificationPort
{
    public function qualifyPostPrescreenAndPublish(
        string $schoolId,
        string $authorId,
        string $postRef,
        string $surfaceKind,
        string $visibilityScope,
        string $prescreenVerdict,
        bool $aiAvailable = true,
        bool $commerceAvailable = true,
    ): SocialConformanceDecision {
        throw new CapabilityUnavailable('community.social.sockit_foundation_qualification', 'community', 'qualified_sockit_modkit_capability_not_configured');
    }

    public function qualifySocialReportAndRealtimeGate(
        string $schoolId,
        string $reporterId,
        string $postRef,
        string $reason,
        bool $aiAvailable = true,
        bool $commerceAvailable = true,
    ): SocialConformanceDecision {
        throw new CapabilityUnavailable('community.social.sockit_foundation_qualification', 'community', 'qualified_sockit_modkit_capability_not_configured');
    }

    public function verifyFoundationP55Predicates(
        string $schoolId,
        string $postRef,
        string $actorAgeBand,
        bool $guardianConsentGranted,
        string $floorScope,
    ): SocialConformanceDecision {
        throw new CapabilityUnavailable('community.social.sockit_foundation_qualification', 'community', 'qualified_sockit_modkit_capability_not_configured');
    }
}

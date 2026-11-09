<?php

declare(strict_types=1);

namespace Social\Contracts\Qualification;

interface SocKitFoundationQualificationPort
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
    ): SocialConformanceDecision;

    public function qualifySocialReportAndRealtimeGate(
        string $schoolId,
        string $reporterId,
        string $postRef,
        string $reason,
        bool $aiAvailable = true,
        bool $commerceAvailable = true,
    ): SocialConformanceDecision;

    public function verifyFoundationP55Predicates(
        string $schoolId,
        string $postRef,
        string $actorAgeBand,
        bool $guardianConsentGranted,
        string $floorScope,
    ): SocialConformanceDecision;
}

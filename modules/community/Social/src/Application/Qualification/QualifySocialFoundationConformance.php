<?php

declare(strict_types=1);

namespace Social\Application\Qualification;

use InvalidArgumentException;
use Social\Contracts\Qualification\SocialConformanceDecision;
use Social\Contracts\Qualification\SocKitFoundationQualificationPort;

/**
 * Qualifies SocKit/ModKit social prescreen/publish/report/realtime/privacy conformance (I43 / H13),
 * including FOUNDATION P5.5 predicates and crisis/report resilience when AI/Commerce are unavailable.
 */
final readonly class QualifySocialFoundationConformance
{
    public function __construct(
        private SocKitFoundationQualificationPort $port,
    ) {}

    public function evaluatePrescreenAndPublish(
        string $schoolId,
        string $authorId,
        string $postRef,
        string $surfaceKind,
        string $visibilityScope,
        string $prescreenVerdict,
        bool $aiAvailable = true,
        bool $commerceAvailable = true,
    ): SocialConformanceDecision {
        foreach ([$schoolId, $authorId, $postRef, $surfaceKind, $visibilityScope] as $required) {
            if (trim($required) === '') {
                throw new InvalidArgumentException('social_conformance_missing_identifier');
            }
        }
        if (! in_array($prescreenVerdict, ['approved', 'held', 'rejected', 'prescreen_unavailable'], true)) {
            throw new InvalidArgumentException('social_conformance_invalid_prescreen_verdict');
        }

        return $this->port->qualifyPostPrescreenAndPublish(
            schoolId: $schoolId,
            authorId: $authorId,
            postRef: $postRef,
            surfaceKind: $surfaceKind,
            visibilityScope: $visibilityScope,
            prescreenVerdict: $prescreenVerdict,
            aiAvailable: $aiAvailable,
            commerceAvailable: $commerceAvailable,
        );
    }

    public function evaluateReportAndRealtimeResilience(
        string $schoolId,
        string $reporterId,
        string $postRef,
        string $reason,
        bool $aiAvailable = true,
        bool $commerceAvailable = true,
    ): SocialConformanceDecision {
        foreach ([$schoolId, $reporterId, $postRef, $reason] as $required) {
            if (trim($required) === '') {
                throw new InvalidArgumentException('social_report_missing_identifier');
            }
        }

        return $this->port->qualifySocialReportAndRealtimeGate(
            schoolId: $schoolId,
            reporterId: $reporterId,
            postRef: $postRef,
            reason: $reason,
            aiAvailable: $aiAvailable,
            commerceAvailable: $commerceAvailable,
        );
    }

    public function verifyFoundationP55(
        string $schoolId,
        string $postRef,
        string $actorAgeBand,
        bool $guardianConsentGranted,
        string $floorScope,
    ): SocialConformanceDecision {
        if (! in_array($actorAgeBand, ['child', 'teen', 'adult', 'unknown'], true)) {
            throw new InvalidArgumentException('social_p55_invalid_age_band');
        }
        if (! in_array($floorScope, ['private_class', 'school_only', 'public_forbidden', 'public'], true)) {
            throw new InvalidArgumentException('social_p55_invalid_floor_scope');
        }

        return $this->port->verifyFoundationP55Predicates(
            schoolId: $schoolId,
            postRef: $postRef,
            actorAgeBand: $actorAgeBand,
            guardianConsentGranted: $guardianConsentGranted,
            floorScope: $floorScope,
        );
    }
}

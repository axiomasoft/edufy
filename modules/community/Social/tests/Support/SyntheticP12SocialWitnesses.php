<?php

declare(strict_types=1);

namespace Social\Tests\Support;

use RuntimeException;
use Social\Contracts\Qualification\SocialConformanceDecision;
use Social\Contracts\Qualification\SocialPrivacyCascadePort;
use Social\Contracts\Qualification\SocKitFoundationQualificationPort;

final class SyntheticP12SocialWitnesses implements SocialPrivacyCascadePort, SocKitFoundationQualificationPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_SOCKIT_MODKIT_SOCIAL_P12_WITNESS';

    /** @var array<string, array<string, mixed>> */
    public array $posts = [];

    /** @var array<string, array<string, mixed>> */
    public array $reports = [];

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
        $published = $prescreenVerdict === 'approved';
        $pubState = match ($prescreenVerdict) {
            'approved' => 'published',
            'held', 'prescreen_unavailable' => 'held_pending_review',
            'rejected' => 'rejected',
            default => 'held_pending_review',
        };

        $this->posts[$postRef] = [
            'school_id' => $schoolId,
            'author_id' => $authorId,
            'surface_kind' => $surfaceKind,
            'visibility_scope' => $visibilityScope,
            'publication_state' => $pubState,
            'realtime_delivered' => $published,
            'source_revision' => 1,
        ];

        return new SocialConformanceDecision(
            conforms: true,
            status: $published ? 'published_after_prescreen' : 'withheld_before_publication',
            schoolId: $schoolId,
            postRef: $postRef,
            publicationState: $pubState,
            realtimeDelivered: $published,
            privacyFloorApplied: true,
            cascadeCompleted: false,
            aiDegradedResilient: ! $aiAvailable,
            commerceDegradedResilient: ! $commerceAvailable,
            reason: $published ? null : 'prescreen_gate_blocked_publication',
            sourceRevision: 1,
            replayed: false,
            witnessKind: self::WITNESS_KIND,
        );
    }

    public function qualifySocialReportAndRealtimeGate(
        string $schoolId,
        string $reporterId,
        string $postRef,
        string $reason,
        bool $aiAvailable = true,
        bool $commerceAvailable = true,
    ): SocialConformanceDecision {
        // Social safety report and crisis signals succeed even when AI or Commerce are unavailable
        $key = $schoolId.':'.$postRef.':'.$reporterId.':'.$reason;
        $replayed = isset($this->reports[$key]);
        $this->reports[$key] = [
            'school_id' => $schoolId,
            'reporter_id' => $reporterId,
            'post_ref' => $postRef,
            'reason' => $reason,
            'ai_available' => $aiAvailable,
            'commerce_available' => $commerceAvailable,
        ];

        return new SocialConformanceDecision(
            conforms: true,
            status: 'report_accepted_resilient',
            schoolId: $schoolId,
            postRef: $postRef,
            publicationState: $this->posts[$postRef]['publication_state'] ?? 'reported_under_review',
            realtimeDelivered: false,
            privacyFloorApplied: true,
            cascadeCompleted: false,
            aiDegradedResilient: ! $aiAvailable,
            commerceDegradedResilient: ! $commerceAvailable,
            reason: $reason,
            sourceRevision: 1,
            replayed: $replayed,
            witnessKind: self::WITNESS_KIND,
        );
    }

    public function verifyFoundationP55Predicates(
        string $schoolId,
        string $postRef,
        string $actorAgeBand,
        bool $guardianConsentGranted,
        string $floorScope,
    ): SocialConformanceDecision {
        $isMinorOrUnknown = in_array($actorAgeBand, ['child', 'teen', 'unknown'], true);
        if ($isMinorOrUnknown && (! $guardianConsentGranted || $floorScope === 'public')) {
            return new SocialConformanceDecision(
                conforms: false,
                status: 'denied_p55_privacy_floor',
                schoolId: $schoolId,
                postRef: $postRef,
                publicationState: 'blocked_by_privacy_floor',
                realtimeDelivered: false,
                privacyFloorApplied: true,
                cascadeCompleted: false,
                aiDegradedResilient: true,
                commerceDegradedResilient: true,
                reason: ! $guardianConsentGranted ? 'minor_guardian_consent_missing' : 'minor_public_scope_forbidden',
                sourceRevision: 1,
                replayed: false,
                witnessKind: self::WITNESS_KIND,
            );
        }

        return new SocialConformanceDecision(
            conforms: true,
            status: 'p55_privacy_floor_satisfied',
            schoolId: $schoolId,
            postRef: $postRef,
            publicationState: 'allowed_within_floor',
            realtimeDelivered: true,
            privacyFloorApplied: true,
            cascadeCompleted: false,
            aiDegradedResilient: true,
            commerceDegradedResilient: true,
            reason: null,
            sourceRevision: 1,
            replayed: false,
            witnessKind: self::WITNESS_KIND,
        );
    }

    public function cascadePrivacyOrModerationRevoke(
        string $schoolId,
        string $subjectId,
        string $postRef,
        string $cascadeTrigger,
        int $sourceRevision,
        bool $underRetentionHold = false,
    ): SocialConformanceDecision {
        $existing = $this->posts[$postRef] ?? [
            'school_id' => $schoolId,
            'author_id' => $subjectId,
            'publication_state' => 'published',
            'realtime_delivered' => true,
            'source_revision' => 0,
        ];

        if ($sourceRevision < $existing['source_revision']) {
            throw new RuntimeException('stale_privacy_cascade_revision');
        }
        $replayed = $sourceRevision === $existing['source_revision'] && ($existing['cascade_trigger'] ?? null) === $cascadeTrigger;

        // Hold preserves evidence record internally but NEVER grants public/peer disclosure
        $newState = $underRetentionHold ? 'withdrawn_retained_under_hold_undisclosed' : 'withdrawn_tombstoned';
        $this->posts[$postRef] = [
            'school_id' => $schoolId,
            'author_id' => $subjectId,
            'publication_state' => $newState,
            'realtime_delivered' => false,
            'source_revision' => $sourceRevision,
            'cascade_trigger' => $cascadeTrigger,
            'under_retention_hold' => $underRetentionHold,
        ];

        return new SocialConformanceDecision(
            conforms: true,
            status: 'cascade_retracted_visibility',
            schoolId: $schoolId,
            postRef: $postRef,
            publicationState: $newState,
            realtimeDelivered: false,
            privacyFloorApplied: true,
            cascadeCompleted: true,
            aiDegradedResilient: true,
            commerceDegradedResilient: true,
            reason: $cascadeTrigger,
            sourceRevision: $sourceRevision,
            replayed: $replayed,
            witnessKind: self::WITNESS_KIND,
        );
    }
}

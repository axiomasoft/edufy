<?php

declare(strict_types=1);

namespace Moderation\Tests\Support;

use Moderation\Contracts\SocialSafety\ModKitSocialSafetyDecision;
use Moderation\Contracts\SocialSafety\ModKitSocialSafetyQualificationPort;
use RuntimeException;

final class SyntheticP12ModerationSocialWitnesses implements ModKitSocialSafetyQualificationPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_MODKIT_SOCIAL_SAFETY_P12_WITNESS';

    /** @var array<string, array<string, mixed>> */
    public array $targets = [];

    public function evaluateSocialSafetyAndCrisisResilience(
        string $schoolId,
        string $targetRef,
        string $targetType,
        string $reportReason,
        bool $isCrisisSignal,
        bool $aiAvailable,
        bool $commerceAvailable,
    ): ModKitSocialSafetyDecision {
        $key = $schoolId.':'.$targetRef;
        $manualFallback = ! $aiAvailable;
        // Outage of AI or Commerce never auto-approves held content or drops crisis/safety reports
        $verdict = $isCrisisSignal
            ? 'crisis_held_for_immediate_human_review'
            : ($aiAvailable ? 'held_for_moderation_review' : 'held_degraded_manual_queue');

        $this->targets[$key] = [
            'school_id' => $schoolId,
            'target_ref' => $targetRef,
            'target_type' => $targetType,
            'verdict' => $verdict,
            'crisis_escalated' => $isCrisisSignal,
            'manual_fallback' => $manualFallback,
            'sanction_revision' => $this->targets[$key]['sanction_revision'] ?? 1,
            'revoked' => false,
        ];

        return new ModKitSocialSafetyDecision(
            admitted: true,
            status: $manualFallback ? 'admitted_via_manual_fallback' : 'admitted_for_moderation',
            schoolId: $schoolId,
            targetRef: $targetRef,
            verdict: $verdict,
            crisisEscalated: $isCrisisSignal,
            manualFallbackUsed: $manualFallback,
            postPublicationRevoked: false,
            sanctionRevision: $this->targets[$key]['sanction_revision'],
            aiAvailable: $aiAvailable,
            commerceAvailable: $commerceAvailable,
            reason: $reportReason,
            replayed: false,
            witnessKind: self::WITNESS_KIND,
        );
    }

    public function applyPostPublicationSafetyCascade(
        string $schoolId,
        string $targetRef,
        string $revokeTrigger,
        int $sanctionRevision,
    ): ModKitSocialSafetyDecision {
        $key = $schoolId.':'.$targetRef;
        $currentRev = $this->targets[$key]['sanction_revision'] ?? 0;
        if ($sanctionRevision < $currentRev) {
            throw new RuntimeException('stale_sanction_or_verdict_revision');
        }
        $replayed = $sanctionRevision === $currentRev && ($this->targets[$key]['revoke_trigger'] ?? null) === $revokeTrigger;

        $this->targets[$key] = [
            'school_id' => $schoolId,
            'target_ref' => $targetRef,
            'verdict' => 'revoked_post_publication',
            'crisis_escalated' => $revokeTrigger === 'crisis_hold',
            'manual_fallback' => false,
            'sanction_revision' => $sanctionRevision,
            'revoked' => true,
            'revoke_trigger' => $revokeTrigger,
        ];

        return new ModKitSocialSafetyDecision(
            admitted: true,
            status: 'post_publication_revoked',
            schoolId: $schoolId,
            targetRef: $targetRef,
            verdict: 'revoked_post_publication',
            crisisEscalated: $revokeTrigger === 'crisis_hold',
            manualFallbackUsed: false,
            postPublicationRevoked: true,
            sanctionRevision: $sanctionRevision,
            aiAvailable: true,
            commerceAvailable: true,
            reason: $revokeTrigger,
            replayed: $replayed,
            witnessKind: self::WITNESS_KIND,
        );
    }
}

<?php

declare(strict_types=1);

namespace Moderation\Application\SocialSafety;

use InvalidArgumentException;
use Moderation\Contracts\SocialSafety\ModKitSocialSafetyDecision;
use Moderation\Contracts\SocialSafety\ModKitSocialSafetyQualificationPort;

/**
 * Qualifies ModKit social report/prescreen/sanction/crisis resilience when AI/Commerce are unavailable
 * and post-publication privacy/safety cascade revoke (I43 / H13).
 */
final readonly class QualifyModKitSocialSafety
{
    public function __construct(
        private ModKitSocialSafetyQualificationPort $port,
    ) {}

    public function evaluateSafetyAndCrisisResilience(
        string $schoolId,
        string $targetRef,
        string $targetType,
        string $reportReason,
        bool $isCrisisSignal,
        bool $aiAvailable = true,
        bool $commerceAvailable = true,
    ): ModKitSocialSafetyDecision {
        foreach ([$schoolId, $targetRef, $targetType, $reportReason] as $required) {
            if (trim($required) === '') {
                throw new InvalidArgumentException('modkit_social_safety_missing_field');
            }
        }
        if (! in_array($targetType, ['soc_post', 'msg_message', 'club_post', 'mkt_listing'], true)) {
            throw new InvalidArgumentException('modkit_social_safety_invalid_target_type');
        }

        return $this->port->evaluateSocialSafetyAndCrisisResilience(
            schoolId: $schoolId,
            targetRef: $targetRef,
            targetType: $targetType,
            reportReason: $reportReason,
            isCrisisSignal: $isCrisisSignal,
            aiAvailable: $aiAvailable,
            commerceAvailable: $commerceAvailable,
        );
    }

    public function cascadePostPublicationRevoke(
        string $schoolId,
        string $targetRef,
        string $revokeTrigger,
        int $sanctionRevision,
    ): ModKitSocialSafetyDecision {
        foreach ([$schoolId, $targetRef, $revokeTrigger] as $required) {
            if (trim($required) === '') {
                throw new InvalidArgumentException('modkit_post_publication_revoke_missing_field');
            }
        }
        if (! in_array($revokeTrigger, ['verdict_revoked', 'sanction_issued', 'privacy_consent_withdrawn', 'crisis_hold'], true)) {
            throw new InvalidArgumentException('modkit_post_publication_invalid_trigger');
        }
        if ($sanctionRevision < 1) {
            throw new InvalidArgumentException('modkit_post_publication_invalid_revision');
        }

        return $this->port->applyPostPublicationSafetyCascade(
            schoolId: $schoolId,
            targetRef: $targetRef,
            revokeTrigger: $revokeTrigger,
            sanctionRevision: $sanctionRevision,
        );
    }
}

<?php

declare(strict_types=1);

namespace Social\Application\Qualification;

use InvalidArgumentException;
use Social\Contracts\Qualification\SocialConformanceDecision;
use Social\Contracts\Qualification\SocialPrivacyCascadePort;

/**
 * Executes post-publication privacy, consent revocation, moderation revoke, and erasure cascades (I43 / H13).
 * Retention hold never authorizes public or peer disclosure.
 */
final readonly class ExecuteSocialPrivacyCascade
{
    public function __construct(
        private SocialPrivacyCascadePort $port,
    ) {}

    public function execute(
        string $schoolId,
        string $subjectId,
        string $postRef,
        string $cascadeTrigger,
        int $sourceRevision,
        bool $underRetentionHold = false,
    ): SocialConformanceDecision {
        foreach ([$schoolId, $subjectId, $postRef] as $required) {
            if (trim($required) === '') {
                throw new InvalidArgumentException('social_privacy_cascade_missing_identifier');
            }
        }
        if (! in_array($cascadeTrigger, ['consent_withdrawn', 'moderation_revoked', 'erasure_requested', 'surface_archived'], true)) {
            throw new InvalidArgumentException('social_privacy_cascade_invalid_trigger');
        }
        if ($sourceRevision < 1) {
            throw new InvalidArgumentException('social_privacy_cascade_invalid_revision');
        }

        return $this->port->cascadePrivacyOrModerationRevoke(
            schoolId: $schoolId,
            subjectId: $subjectId,
            postRef: $postRef,
            cascadeTrigger: $cascadeTrigger,
            sourceRevision: $sourceRevision,
            underRetentionHold: $underRetentionHold,
        );
    }
}

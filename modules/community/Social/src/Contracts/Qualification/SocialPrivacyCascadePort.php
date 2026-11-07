<?php

declare(strict_types=1);

namespace Social\Contracts\Qualification;

interface SocialPrivacyCascadePort
{
    public function cascadePrivacyOrModerationRevoke(
        string $schoolId,
        string $subjectId,
        string $postRef,
        string $cascadeTrigger,
        int $sourceRevision,
        bool $underRetentionHold = false,
    ): SocialConformanceDecision;
}

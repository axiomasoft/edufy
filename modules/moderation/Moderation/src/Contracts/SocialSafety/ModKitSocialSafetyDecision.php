<?php

declare(strict_types=1);

namespace Moderation\Contracts\SocialSafety;

/**
 * Decision for ModKit social safety report/prescreen/crisis resilience and post-publication revoke (I43 / H13).
 */
final readonly class ModKitSocialSafetyDecision
{
    public function __construct(
        public bool $admitted,
        public string $status,
        public string $schoolId,
        public string $targetRef,
        public string $verdict,
        public bool $crisisEscalated,
        public bool $manualFallbackUsed,
        public bool $postPublicationRevoked,
        public int $sanctionRevision,
        public bool $aiAvailable,
        public bool $commerceAvailable,
        public ?string $reason = null,
        public bool $replayed = false,
        public ?string $witnessKind = null,
    ) {}
}

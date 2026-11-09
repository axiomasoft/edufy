<?php

declare(strict_types=1);

namespace Social\Contracts\Qualification;

/**
 * Conformance decision for SocKit/ModKit social prescreen, publish, report,
 * realtime, privacy floor, and post-publication cascade (I43 / H13).
 */
final readonly class SocialConformanceDecision
{
    public function __construct(
        public bool $conforms,
        public string $status,
        public string $schoolId,
        public string $postRef,
        public string $publicationState,
        public bool $realtimeDelivered,
        public bool $privacyFloorApplied,
        public bool $cascadeCompleted,
        public bool $aiDegradedResilient,
        public bool $commerceDegradedResilient,
        public ?string $reason = null,
        public int $sourceRevision = 1,
        public bool $replayed = false,
        public ?string $witnessKind = null,
    ) {}
}

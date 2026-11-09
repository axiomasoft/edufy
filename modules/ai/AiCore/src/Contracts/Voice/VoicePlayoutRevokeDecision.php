<?php

declare(strict_types=1);

namespace AiCore\Contracts\Voice;

/**
 * Decision for voice continuity closure, barge-in cut, or consent revocation (I42 / H11).
 */
final readonly class VoicePlayoutRevokeDecision
{
    public function __construct(
        public bool $revoked,
        public string $sessionId,
        public string $targetKey,
        public string $reason,
        public int $closureRevision,
        public bool $suppressedTail,
        public bool $textFallbackRetained,
        public bool $preservedActionEffects,
        public bool $replayed = false,
        public ?string $witnessKind = null,
    ) {}
}

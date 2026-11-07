<?php

declare(strict_types=1);

namespace Messenger\Contracts\Voice;

/**
 * Receipt for Messenger visible transcript projection of voice turns and playout/barge-in/revoke states (I42 / H11).
 */
final readonly class VoiceTranscriptPlayoutReceipt
{
    /**
     * @param  list<array{start: int, end: int}>  $displayedCodepointRanges
     * @param  list<array{start: int, end: int}>  $playedMsRanges
     */
    public function __construct(
        public string $status,
        public string $channelRef,
        public string $sessionId,
        public string $utteranceId,
        public string $turnId,
        public string $plannedText,
        public ?string $heardText,
        public string $heardCertainty,
        public array $displayedCodepointRanges = [],
        public array $playedMsRanges = [],
        public ?int $interruptedAtMs = null,
        public int $generationEpoch = 1,
        public int $closureRevision = 0,
        public bool $revoked = false,
        public ?string $revokeReason = null,
        public bool $replayed = false,
        public ?string $witnessKind = null,
    ) {}
}

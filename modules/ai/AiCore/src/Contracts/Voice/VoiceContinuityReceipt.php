<?php

declare(strict_types=1);

namespace AiCore\Contracts\Voice;

/**
 * Receipt for live text<->voice continuity and playout portion testimony (I42 / H11).
 * Heard text remains strictly null ('unknown') per I27-loqum and I41 contracts.
 */
final readonly class VoiceContinuityReceipt
{
    /**
     * @param  list<array{start: int, end: int}>  $attestedPortions
     */
    public function __construct(
        public string $status,
        public string $sessionId,
        public string $utteranceId,
        public ?string $turnId,
        public ?string $bindingKey,
        public int $generationEpoch,
        public int $closureRevision,
        public ?string $plannedTranscript,
        public ?string $heardTranscript,
        public string $heardCertainty,
        public array $attestedPortions = [],
        public ?int $interruptedAtMs = null,
        public bool $replayed = false,
        public ?string $reason = null,
        public ?string $witnessKind = null,
    ) {}
}

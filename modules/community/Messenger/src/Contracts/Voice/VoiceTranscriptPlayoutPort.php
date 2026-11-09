<?php

declare(strict_types=1);

namespace Messenger\Contracts\Voice;

interface VoiceTranscriptPlayoutPort
{
    /**
     * @param  list<array{start: int, end: int}>  $displayedCodepointRanges
     * @param  list<array{start: int, end: int}>  $playedMsRanges
     */
    public function projectVoiceTurnTranscript(
        string $schoolId,
        string $channelRef,
        string $sessionId,
        string $utteranceId,
        string $turnId,
        string $plannedText,
        array $displayedCodepointRanges,
        array $playedMsRanges,
        ?int $interruptedAtMs,
        int $generationEpoch,
        int $closureRevision,
    ): VoiceTranscriptPlayoutReceipt;

    public function applyBargeInOrRevokeCut(
        string $schoolId,
        string $channelRef,
        string $sessionId,
        string $utteranceId,
        string $reason,
        ?int $interruptedAtMs,
        int $expectedClosureRevision,
    ): VoiceTranscriptPlayoutReceipt;
}

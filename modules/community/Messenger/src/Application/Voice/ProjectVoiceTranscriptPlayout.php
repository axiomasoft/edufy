<?php

declare(strict_types=1);

namespace Messenger\Application\Voice;

use InvalidArgumentException;
use Messenger\Contracts\Voice\VoiceTranscriptPlayoutPort;
use Messenger\Contracts\Voice\VoiceTranscriptPlayoutReceipt;

/**
 * Projects planned vs heard voice transcript into Messenger without creating a second Turn or inferring heard text (I42 / H11).
 */
final readonly class ProjectVoiceTranscriptPlayout
{
    public function __construct(
        private VoiceTranscriptPlayoutPort $port,
    ) {}

    /**
     * @param  list<array{start: int, end: int}>  $displayedCodepointRanges
     * @param  list<array{start: int, end: int}>  $playedMsRanges
     */
    public function project(
        string $schoolId,
        string $channelRef,
        string $sessionId,
        string $utteranceId,
        string $turnId,
        string $plannedText,
        array $displayedCodepointRanges = [],
        array $playedMsRanges = [],
        ?int $interruptedAtMs = null,
        int $generationEpoch = 1,
        int $closureRevision = 0,
    ): VoiceTranscriptPlayoutReceipt {
        foreach ([$schoolId, $channelRef, $sessionId, $utteranceId, $turnId, $plannedText] as $required) {
            if (trim($required) === '') {
                throw new InvalidArgumentException('voice_transcript_projection_missing_field');
            }
        }
        if ($generationEpoch < 1 || $closureRevision < 0) {
            throw new InvalidArgumentException('voice_transcript_projection_invalid_epoch_or_revision');
        }
        $this->validateRanges($displayedCodepointRanges, null);
        $this->validateRanges($playedMsRanges, $interruptedAtMs);

        $receipt = $this->port->projectVoiceTurnTranscript(
            schoolId: $schoolId,
            channelRef: $channelRef,
            sessionId: $sessionId,
            utteranceId: $utteranceId,
            turnId: $turnId,
            plannedText: $plannedText,
            displayedCodepointRanges: $displayedCodepointRanges,
            playedMsRanges: $playedMsRanges,
            interruptedAtMs: $interruptedAtMs,
            generationEpoch: $generationEpoch,
            closureRevision: $closureRevision,
        );

        return new VoiceTranscriptPlayoutReceipt(
            status: $receipt->status,
            channelRef: $receipt->channelRef,
            sessionId: $receipt->sessionId,
            utteranceId: $receipt->utteranceId,
            turnId: $receipt->turnId,
            plannedText: $receipt->plannedText,
            heardText: null,
            heardCertainty: 'unknown',
            displayedCodepointRanges: $receipt->displayedCodepointRanges,
            playedMsRanges: $receipt->playedMsRanges,
            interruptedAtMs: $receipt->interruptedAtMs,
            generationEpoch: $receipt->generationEpoch,
            closureRevision: $receipt->closureRevision,
            revoked: $receipt->revoked,
            revokeReason: $receipt->revokeReason,
            replayed: $receipt->replayed,
            witnessKind: $receipt->witnessKind,
        );
    }

    public function cutOrRevoke(
        string $schoolId,
        string $channelRef,
        string $sessionId,
        string $utteranceId,
        string $reason,
        ?int $interruptedAtMs,
        int $expectedClosureRevision,
    ): VoiceTranscriptPlayoutReceipt {
        if (! in_array($reason, ['barge_in_interrupted', 'source_revoked', 'consent_revoked', 'moderation_revoked', 'response_superseded'], true)) {
            throw new InvalidArgumentException('invalid_voice_transcript_cut_reason');
        }

        return $this->port->applyBargeInOrRevokeCut(
            schoolId: $schoolId,
            channelRef: $channelRef,
            sessionId: $sessionId,
            utteranceId: $utteranceId,
            reason: $reason,
            interruptedAtMs: $interruptedAtMs,
            expectedClosureRevision: $expectedClosureRevision,
        );
    }

    /**
     * @param  list<array{start: int, end: int}>  $ranges
     */
    private function validateRanges(array $ranges, ?int $cutoff): void
    {
        $lastEnd = 0;
        foreach ($ranges as $r) {
            $start = $r['start'] ?? -1;
            $end = $r['end'] ?? -1;
            if (! is_int($start) || ! is_int($end) || $start < $lastEnd || $end <= $start) {
                throw new InvalidArgumentException('voice_transcript_ranges_must_be_disjoint_and_ordered');
            }
            if ($cutoff !== null && $end > $cutoff) {
                throw new InvalidArgumentException('played_range_cannot_exceed_interrupted_at_ms');
            }
            $lastEnd = $end;
        }
    }
}

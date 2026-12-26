<?php

declare(strict_types=1);

namespace Messenger\Application\Voice;

use InvalidArgumentException;
use Messenger\Contracts\Voice\VoiceTranscriptPlayoutPort;
use Messenger\Contracts\Voice\VoiceTranscriptPlayoutReceipt;

/**
 * Projects planned vs heard voice transcript into Messenger without creating a second Turn or inferring heard text from display offsets (I42 / H11).
 */
final readonly class ProjectVoiceTranscriptPlayout
{
    public function __construct(
        private VoiceTranscriptPlayoutPort $port,
    ) {}

    /**
     * @param  list<array{start: int, end: int}>  $displayedCodepointRanges
     * @param  list<array{start: int, end: int}>  $playedMsRanges
     * @param  list<array{word: string, start: int, end: int}>|null  $wordTimingMap  Verified timings for this response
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
        ?int $totalDurationMs = null,
        ?array $wordTimingMap = null,
    ): VoiceTranscriptPlayoutReceipt {
        foreach ([$schoolId, $channelRef, $sessionId, $utteranceId, $turnId, $plannedText] as $required) {
            if (trim($required) === '') {
                throw new InvalidArgumentException('voice_transcript_projection_missing_field');
            }
        }
        if ($generationEpoch < 1 || $closureRevision < 0) {
            throw new InvalidArgumentException('voice_transcript_projection_invalid_epoch_or_revision');
        }
        self::validateRanges($displayedCodepointRanges);
        $playout = self::summarize($playedMsRanges, $interruptedAtMs, $totalDurationMs, $wordTimingMap);

        $receipt = $this->port->projectVoiceTurnTranscript(
            schoolId: $schoolId,
            channelRef: $channelRef,
            sessionId: $sessionId,
            utteranceId: $utteranceId,
            turnId: $turnId,
            plannedText: $plannedText,
            displayedCodepointRanges: $displayedCodepointRanges,
            playedMsRanges: $playout['portions'],
            interruptedAtMs: $interruptedAtMs,
            generationEpoch: $generationEpoch,
            closureRevision: $closureRevision,
        );

        // A replay can return older evidence. Never attach a different response's map.
        $sameResponse = ! $receipt->revoked && $receipt->generationEpoch === $generationEpoch
            && $receipt->plannedText === $plannedText && $receipt->playedMsRanges === $playout['portions'];

        return new VoiceTranscriptPlayoutReceipt(
            status: $receipt->status,
            channelRef: $receipt->channelRef,
            sessionId: $receipt->sessionId,
            utteranceId: $receipt->utteranceId,
            turnId: $receipt->turnId,
            plannedText: $receipt->plannedText,
            heardText: $sameResponse ? $playout['heard_transcript'] : null,
            heardCertainty: $sameResponse ? $playout['heard_certainty'] : 'unknown',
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
     * All times are offsets from the start of this response, even across reconnects.
     *
     * @param  list<array{start: int, end: int}>  $portions
     * @param  list<array{word: string, start: int, end: int}>|null  $wordTimingMap
     * @return array{portions: list<array{start: int, end: int}>, union_played_ms: int,
     *     contiguous_prefix_ms: int, unknown_gap_ms: int, unplayed_tail_ms: int|null,
     *     heard_transcript: string|null, heard_certainty: string,
     *     possibly_heard: list<array{word: string, start: int, end: int, certainty: string}>}
     */
    public static function summarize(
        array $portions,
        ?int $interruptedAtMs = null,
        ?int $totalDurationMs = null,
        ?array $wordTimingMap = null,
    ): array {
        if ($interruptedAtMs < 0 || $totalDurationMs < 0
            || ($totalDurationMs !== null && $interruptedAtMs > $totalDurationMs)) {
            throw new InvalidArgumentException('invalid_voice_playout_duration');
        }

        $cutoff = $interruptedAtMs ?? $totalDurationMs;
        self::validateRanges($portions, ordered: false);
        usort($portions, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $merged = [];
        foreach ($portions as $range) {
            if ($cutoff !== null && $range['end'] > $cutoff) {
                throw new InvalidArgumentException('played_range_cannot_exceed_interrupted_at_ms');
            }
            $last = array_key_last($merged);
            if ($last !== null && $range['start'] <= $merged[$last]['end']) {
                $merged[$last]['end'] = max($merged[$last]['end'], $range['end']);
            } else {
                $merged[] = $range;
            }
        }

        $union = 0;
        foreach ($merged as $range) {
            $union += $range['end'] - $range['start'];
        }
        $prefix = ($merged[0]['start'] ?? null) === 0 ? $merged[0]['end'] : 0;
        $through = $cutoff ?? ($merged === [] ? 0 : $merged[array_key_last($merged)]['end']);
        $confirmed = $possible = [];
        self::validateRanges($wordTimingMap ?? [], words: true);
        $index = 0;
        foreach ($wordTimingMap ?? [] as $word) {
            if ($totalDurationMs !== null && $word['end'] > $totalDurationMs) {
                throw new InvalidArgumentException('invalid_voice_word_timing');
            }
            if ($word['end'] <= $prefix) {
                $confirmed[] = $word['word'];

                continue;
            }
            while (isset($merged[$index]) && $merged[$index]['end'] <= $word['start']) {
                $index++;
            }
            if (isset($merged[$index]) && $merged[$index]['start'] <= $word['start']
                && $word['end'] <= $merged[$index]['end']) {
                $possible[] = ['word' => $word['word'], 'start' => $word['start'], 'end' => $word['end'], 'certainty' => 'partial'];
            }
        }

        return [
            'portions' => $merged,
            'union_played_ms' => $union,
            'contiguous_prefix_ms' => $prefix,
            'unknown_gap_ms' => $through - $union,
            'unplayed_tail_ms' => $totalDurationMs === null ? null : $totalDurationMs - $through,
            'heard_transcript' => $confirmed === [] ? null : implode(' ', $confirmed),
            'heard_certainty' => $confirmed === [] ? 'unknown' : 'confirmed_prefix',
            'possibly_heard' => $possible,
        ];
    }

    /** @param list<array<string, mixed>> $ranges */
    private static function validateRanges(array $ranges, bool $ordered = true, bool $words = false): void
    {
        $lastEnd = 0;
        foreach ($ranges as $r) {
            $start = $r['start'] ?? -1;
            $end = $r['end'] ?? -1;
            if (! is_int($start) || ! is_int($end) || $start < 0 || $end <= $start || ($ordered && $start < $lastEnd)) {
                throw new InvalidArgumentException('voice_transcript_ranges_must_be_disjoint_and_ordered');
            }
            if ($words && (! is_string($r['word'] ?? null) || trim($r['word']) === '')) {
                throw new InvalidArgumentException('invalid_voice_word_timing');
            }
            $lastEnd = $end;
        }
    }
}

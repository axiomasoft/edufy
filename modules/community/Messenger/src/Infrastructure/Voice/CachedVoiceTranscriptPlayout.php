<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Voice;

use Closure;
use Illuminate\Cache\Repository;
use Messenger\Contracts\Voice\VoiceTranscriptPlayoutPort;
use Messenger\Contracts\Voice\VoiceTranscriptPlayoutReceipt;
use RuntimeException;

/** Serialize updates to the same projection across HTTP requests and workers. */
final class CachedVoiceTranscriptPlayout implements VoiceTranscriptPlayoutPort
{
    public function __construct(private readonly Repository $cache) {}

    public function projectVoiceTurnTranscript(
        string $schoolId, string $channelRef, string $sessionId, string $utteranceId, string $turnId,
        string $plannedText, array $displayedCodepointRanges, array $playedMsRanges, ?int $interruptedAtMs,
        int $generationEpoch, int $closureRevision,
    ): VoiceTranscriptPlayoutReceipt {
        $key = $this->key($schoolId, $channelRef, $sessionId, $utteranceId);

        return $this->update($key, static function (?VoiceTranscriptPlayoutReceipt $prior) use (
            $channelRef, $sessionId, $utteranceId, $turnId, $plannedText, $displayedCodepointRanges,
            $playedMsRanges, $interruptedAtMs, $generationEpoch, $closureRevision,
        ): VoiceTranscriptPlayoutReceipt {
            if ($prior?->revoked) {
                throw new RuntimeException('cannot_project_revoked_voice_utterance');
            }
            if ($prior !== null && ($prior->turnId !== $turnId || $prior->generationEpoch !== $generationEpoch
                || $prior->plannedText !== $plannedText || $prior->closureRevision !== $closureRevision
                || $prior->status === 'barge_in_cut')) {
                throw new RuntimeException('voice_projection_conflict');
            }

            return new VoiceTranscriptPlayoutReceipt(
                'projected', $channelRef, $sessionId, $utteranceId, $turnId, $plannedText, null, 'unknown',
                $displayedCodepointRanges, $playedMsRanges, $interruptedAtMs, $generationEpoch,
                $closureRevision, replayed: $prior !== null,
            );
        });
    }

    public function applyBargeInOrRevokeCut(
        string $schoolId, string $channelRef, string $sessionId, string $utteranceId, string $reason,
        ?int $interruptedAtMs, int $expectedClosureRevision,
    ): VoiceTranscriptPlayoutReceipt {
        $key = $this->key($schoolId, $channelRef, $sessionId, $utteranceId);

        return $this->update($key, static function (?VoiceTranscriptPlayoutReceipt $prior) use (
            $expectedClosureRevision, $interruptedAtMs, $reason,
        ): VoiceTranscriptPlayoutReceipt {
            if ($prior === null || $prior->revoked || $prior->closureRevision !== $expectedClosureRevision) {
                throw new RuntimeException('closure_revision_fence_mismatch');
            }
            $revoke = $reason !== 'barge_in_interrupted';
            $cut = $interruptedAtMs ?? $prior->interruptedAtMs;
            $played = [];
            foreach ($prior->playedMsRanges as $range) {
                if ($cut === null || $range['start'] < $cut) {
                    $played[] = ['start' => $range['start'], 'end' => min($cut ?? $range['end'], $range['end'])];
                }
            }

            return new VoiceTranscriptPlayoutReceipt(
                $revoke ? 'revoked' : 'barge_in_cut', $prior->channelRef, $prior->sessionId, $prior->utteranceId,
                $prior->turnId, $revoke ? '' : $prior->plannedText, null, 'unknown',
                $revoke ? [] : $prior->displayedCodepointRanges, $revoke ? [] : $played, $cut,
                $prior->generationEpoch, $expectedClosureRevision + 1, $revoke, $revoke ? $reason : null,
            );
        });
    }

    private function key(string ...$parts): string
    {
        return 'messenger:voice:'.hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }

    /** @param Closure(?VoiceTranscriptPlayoutReceipt): VoiceTranscriptPlayoutReceipt $change */
    private function update(string $key, Closure $change): VoiceTranscriptPlayoutReceipt
    {
        return $this->cache->withoutOverlapping($key.':lock', function () use ($key, $change): VoiceTranscriptPlayoutReceipt {
            $prior = $this->cache->get($key);
            if ($prior !== null && ! $prior instanceof VoiceTranscriptPlayoutReceipt) {
                throw new RuntimeException('invalid_voice_projection');
            }
            $receipt = $change($prior);
            if (! $this->cache->put($key, $receipt, 86400)) {
                throw new RuntimeException('voice_projection_write_failed');
            }

            return $receipt;
        }, 10);
    }
}

<?php

declare(strict_types=1);

namespace Messenger\Tests\Support;

use Messenger\Contracts\Voice\VoiceTranscriptPlayoutPort;
use Messenger\Contracts\Voice\VoiceTranscriptPlayoutReceipt;
use RuntimeException;

final class SyntheticP12MessengerVoiceWitnesses implements VoiceTranscriptPlayoutPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_MESSENGER_VOICE_PLAYOUT_P12_WITNESS';

    /** @var array<string, array<string, mixed>> */
    public array $projections = [];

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
    ): VoiceTranscriptPlayoutReceipt {
        $key = $sessionId.':'.$utteranceId;
        if (isset($this->projections[$key])) {
            $existing = $this->projections[$key];
            if ($existing['revoked']) {
                throw new RuntimeException('cannot_project_revoked_voice_utterance');
            }
            if ($existing['turn_id'] !== $turnId) {
                throw new RuntimeException('utterance_already_bound_to_different_turn');
            }
            $this->projections[$key]['displayed_ranges'] = $displayedCodepointRanges;
            $this->projections[$key]['played_ranges'] = $playedMsRanges;
            $this->projections[$key]['interrupted_at_ms'] = $interruptedAtMs;

            return new VoiceTranscriptPlayoutReceipt(
                status: 'projected',
                channelRef: $channelRef,
                sessionId: $sessionId,
                utteranceId: $utteranceId,
                turnId: $turnId,
                plannedText: $plannedText,
                heardText: null,
                heardCertainty: 'unknown',
                displayedCodepointRanges: $displayedCodepointRanges,
                playedMsRanges: $playedMsRanges,
                interruptedAtMs: $interruptedAtMs,
                generationEpoch: $generationEpoch,
                closureRevision: $existing['closure_revision'],
                revoked: false,
                revokeReason: null,
                replayed: true,
                witnessKind: self::WITNESS_KIND,
            );
        }

        $this->projections[$key] = [
            'school_id' => $schoolId,
            'channel_ref' => $channelRef,
            'session_id' => $sessionId,
            'utterance_id' => $utteranceId,
            'turn_id' => $turnId,
            'planned_text' => $plannedText,
            'displayed_ranges' => $displayedCodepointRanges,
            'played_ranges' => $playedMsRanges,
            'interrupted_at_ms' => $interruptedAtMs,
            'generation_epoch' => $generationEpoch,
            'closure_revision' => $closureRevision,
            'revoked' => false,
            'revoke_reason' => null,
        ];

        return new VoiceTranscriptPlayoutReceipt(
            status: 'projected',
            channelRef: $channelRef,
            sessionId: $sessionId,
            utteranceId: $utteranceId,
            turnId: $turnId,
            plannedText: $plannedText,
            heardText: null,
            heardCertainty: 'unknown',
            displayedCodepointRanges: $displayedCodepointRanges,
            playedMsRanges: $playedMsRanges,
            interruptedAtMs: $interruptedAtMs,
            generationEpoch: $generationEpoch,
            closureRevision: $closureRevision,
            revoked: false,
            revokeReason: null,
            replayed: false,
            witnessKind: self::WITNESS_KIND,
        );
    }

    public function applyBargeInOrRevokeCut(
        string $schoolId,
        string $channelRef,
        string $sessionId,
        string $utteranceId,
        string $reason,
        ?int $interruptedAtMs,
        int $expectedClosureRevision,
    ): VoiceTranscriptPlayoutReceipt {
        $key = $sessionId.':'.$utteranceId;
        $existing = $this->projections[$key] ?? null;
        if ($existing === null) {
            throw new RuntimeException('voice_projection_not_found');
        }
        if ($existing['closure_revision'] !== $expectedClosureRevision) {
            throw new RuntimeException('closure_revision_fence_mismatch');
        }

        $isRevoke = in_array($reason, ['source_revoked', 'consent_revoked', 'moderation_revoked', 'response_superseded'], true);
        $this->projections[$key]['closure_revision']++;
        $this->projections[$key]['interrupted_at_ms'] = $interruptedAtMs;
        if ($isRevoke) {
            $this->projections[$key]['revoked'] = true;
            $this->projections[$key]['revoke_reason'] = $reason;
        }

        return new VoiceTranscriptPlayoutReceipt(
            status: $isRevoke ? 'revoked' : 'barge_in_cut',
            channelRef: $channelRef,
            sessionId: $sessionId,
            utteranceId: $utteranceId,
            turnId: $existing['turn_id'],
            plannedText: $existing['planned_text'],
            heardText: null,
            heardCertainty: 'unknown',
            displayedCodepointRanges: $existing['displayed_ranges'],
            playedMsRanges: $existing['played_ranges'],
            interruptedAtMs: $interruptedAtMs,
            generationEpoch: $existing['generation_epoch'],
            closureRevision: $this->projections[$key]['closure_revision'],
            revoked: $isRevoke,
            revokeReason: $isRevoke ? $reason : null,
            replayed: false,
            witnessKind: self::WITNESS_KIND,
        );
    }
}

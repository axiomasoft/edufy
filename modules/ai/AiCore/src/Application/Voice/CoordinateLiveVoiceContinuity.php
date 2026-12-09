<?php

declare(strict_types=1);

namespace AiCore\Application\Voice;

use AiCore\Contracts\Voice\LiveVoiceContinuityPort;
use AiCore\Contracts\Voice\VoiceContinuityReceipt;
use AiCore\Contracts\Voice\VoicePlayoutRevokeDecision;
use InvalidArgumentException;

/**
 * Coordinates text<->voice continuity with Loqum 0.3.0 STT/TTS, interrupt/reconnect/revoke/duplicate
 * handling, and planned-vs-heard transcript separation under current voice consent (I42 / H11).
 */
final readonly class CoordinateLiveVoiceContinuity
{
    public function __construct(
        private LiveVoiceContinuityPort $port,
    ) {}

    public function admitUtterance(
        string $schoolId,
        string $sessionId,
        string $learnerId,
        string $assistantBindingId,
        string $inputKey,
        string $inputItemId,
        string $audioHash,
        int $authRevision,
        int $contextRevision,
        string $consentRef,
        bool $voiceConsentGranted = true,
    ): VoiceContinuityReceipt {
        foreach ([$schoolId, $sessionId, $learnerId, $assistantBindingId, $inputKey, $inputItemId, $consentRef] as $value) {
            if (trim($value) === '' || strlen($value) > 256) {
                throw new InvalidArgumentException('voice_continuity_invalid_identifier');
            }
        }
        if ($authRevision < 0 || $contextRevision < 0) {
            throw new InvalidArgumentException('voice_continuity_invalid_revision_fence');
        }
        if (preg_match('/^sha-256:[0-9a-f]{64}$/', $audioHash) !== 1) {
            throw new InvalidArgumentException('voice_continuity_invalid_audio_hash_digest');
        }
        if (! $voiceConsentGranted) {
            return new VoiceContinuityReceipt(
                status: 'denied_voice_consent_missing',
                sessionId: $sessionId,
                utteranceId: '',
                turnId: null,
                bindingKey: null,
                generationEpoch: 0,
                closureRevision: 0,
                plannedTranscript: null,
                heardTranscript: null,
                heardCertainty: 'unknown',
                reason: 'platform_voice_processing_consent_required',
            );
        }

        return $this->port->admitVoiceUtterance(
            schoolId: $schoolId,
            sessionId: $sessionId,
            learnerId: $learnerId,
            assistantBindingId: $assistantBindingId,
            inputKey: $inputKey,
            inputItemId: $inputItemId,
            audioHash: $audioHash,
            authRevision: $authRevision,
            contextRevision: $contextRevision,
            consentRef: $consentRef,
            voiceConsentGranted: $voiceConsentGranted,
        );
    }

    /**
     * @param  list<array{event_id: string, position: int, text: string}>  $finalEventRoster
     */
    public function finalizeUtterance(
        string $schoolId,
        string $sessionId,
        string $inputKey,
        array $finalEventRoster,
        int $authRevision,
        int $contextRevision,
        bool $isInterim = false,
    ): VoiceContinuityReceipt {
        if ($isInterim) {
            throw new InvalidArgumentException('interim_segment_cannot_create_turn_or_effect');
        }
        if ($finalEventRoster === [] || count($finalEventRoster) > 256) {
            throw new InvalidArgumentException('voice_finalization_roster_out_of_bounds');
        }
        $seenEvents = [];
        foreach ($finalEventRoster as $idx => $entry) {
            $eventId = $entry['event_id'] ?? '';
            $pos = $entry['position'] ?? -1;
            $text = $entry['text'] ?? '';
            if (! is_string($eventId) || trim($eventId) === '' || $pos !== $idx || isset($seenEvents[$eventId]) || ! is_string($text) || trim($text) === '') {
                throw new InvalidArgumentException('voice_finalization_roster_not_contiguous_or_duplicate');
            }
            $seenEvents[$eventId] = true;
        }

        return $this->port->finalizeUtteranceIntoTurn(
            schoolId: $schoolId,
            sessionId: $sessionId,
            inputKey: $inputKey,
            finalEventRoster: $finalEventRoster,
            authRevision: $authRevision,
            contextRevision: $contextRevision,
            isInterim: false,
        );
    }

    public function bindPlayoutBeforeTts(
        string $schoolId,
        string $sessionId,
        string $utteranceId,
        string $bindingKey,
        string $responseRef,
        int $responseVersion,
        string $responseHash,
        string $mediaItemId,
        int $durationMs,
        int $textLengthCodepoints,
        string $plannedText,
        int $authRevision,
        int $contextRevision,
    ): VoiceContinuityReceipt {
        if ($responseVersion < 1 || $durationMs < 1 || $durationMs > 3_600_000 || $textLengthCodepoints < 0 || $textLengthCodepoints > 65_536) {
            throw new InvalidArgumentException('voice_media_binding_bounds_invalid');
        }
        if (preg_match('/^sha-256:[0-9a-f]{64}$/', $responseHash) !== 1) {
            throw new InvalidArgumentException('voice_media_binding_invalid_response_hash');
        }

        $receipt = $this->port->bindBeforeTtsPlayout(
            schoolId: $schoolId,
            sessionId: $sessionId,
            utteranceId: $utteranceId,
            bindingKey: $bindingKey,
            responseRef: $responseRef,
            responseVersion: $responseVersion,
            responseHash: $responseHash,
            mediaItemId: $mediaItemId,
            durationMs: $durationMs,
            textLengthCodepoints: $textLengthCodepoints,
            plannedText: $plannedText,
            authRevision: $authRevision,
            contextRevision: $contextRevision,
        );

        // Enforce I41 invariant: heardTranscript is never inferred from plannedText or media binding
        return new VoiceContinuityReceipt(
            status: $receipt->status,
            sessionId: $receipt->sessionId,
            utteranceId: $receipt->utteranceId,
            turnId: $receipt->turnId,
            bindingKey: $receipt->bindingKey,
            generationEpoch: $receipt->generationEpoch,
            closureRevision: $receipt->closureRevision,
            plannedTranscript: $receipt->plannedTranscript,
            heardTranscript: null,
            heardCertainty: 'unknown',
            attestedPortions: $receipt->attestedPortions,
            interruptedAtMs: $receipt->interruptedAtMs,
            replayed: $receipt->replayed,
            reason: $receipt->reason,
            witnessKind: $receipt->witnessKind,
        );
    }

    /**
     * @param  list<array{start: int, end: int}>  $portions
     */
    public function recordPortionOrInterrupt(
        string $schoolId,
        string $sessionId,
        string $bindingKey,
        string $receiptKey,
        string $kind,
        array $portions,
        ?int $interruptedAtMs,
        int $generationEpoch,
        int $closureRevision,
        int $revision,
        int $authRevision,
        int $contextRevision,
        ?string $utteranceId = null,
    ): VoiceContinuityReceipt {
        if (! in_array($kind, ['displayed', 'played', 'interrupted'], true)) {
            throw new InvalidArgumentException('voice_receipt_invalid_kind');
        }
        if ($kind !== 'interrupted' && ($portions === [] || $interruptedAtMs !== null)) {
            throw new InvalidArgumentException('non_interrupted_receipt_requires_portions_only');
        }
        if ($kind === 'interrupted' && ($interruptedAtMs === null || $interruptedAtMs < 0)) {
            throw new InvalidArgumentException('interrupted_receipt_requires_interrupted_at_ms');
        }
        $lastEnd = 0;
        foreach ($portions as $range) {
            $start = $range['start'] ?? -1;
            $end = $range['end'] ?? -1;
            if (! is_int($start) || ! is_int($end) || $start < $lastEnd || $end <= $start) {
                throw new InvalidArgumentException('voice_receipt_portions_must_be_ordered_disjoint_positive');
            }
            if ($kind === 'interrupted' && $interruptedAtMs !== null && $end > $interruptedAtMs) {
                throw new InvalidArgumentException('interrupted_receipt_cannot_claim_portion_beyond_cutoff');
            }
            $lastEnd = $end;
        }

        return $this->port->recordPlayoutPortionOrInterrupt(
            schoolId: $schoolId,
            sessionId: $sessionId,
            bindingKey: $bindingKey,
            receiptKey: $receiptKey,
            kind: $kind,
            portions: $portions,
            interruptedAtMs: $interruptedAtMs,
            generationEpoch: $generationEpoch,
            closureRevision: $closureRevision,
            revision: $revision,
            authRevision: $authRevision,
            contextRevision: $contextRevision,
            utteranceId: $utteranceId,
        );
    }

    public function revokeOrClose(
        string $schoolId,
        string $sessionId,
        string $targetKey,
        string $reason,
        int $expectedRevision,
        int $authRevision,
        int $contextRevision,
    ): VoicePlayoutRevokeDecision {
        if (! in_array($reason, ['source_revoked', 'response_superseded', 'session_closed', 'consent_withdrawn'], true)) {
            throw new InvalidArgumentException('voice_closure_invalid_reason');
        }

        return $this->port->revokeOrCloseVoiceContinuity(
            schoolId: $schoolId,
            sessionId: $sessionId,
            targetKey: $targetKey,
            reason: $reason,
            expectedRevision: $expectedRevision,
            authRevision: $authRevision,
            contextRevision: $contextRevision,
        );
    }
}

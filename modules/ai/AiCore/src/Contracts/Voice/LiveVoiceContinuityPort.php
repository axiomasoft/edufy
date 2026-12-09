<?php

declare(strict_types=1);

namespace AiCore\Contracts\Voice;

/**
 * Port for Loqum 0.3.0 live voice STT/TTS continuity, before-TTS media binding,
 * interrupt/reconnect/duplicate handling, and planned-vs-heard separation (I42 / H11).
 */
interface LiveVoiceContinuityPort
{
    public function admitVoiceUtterance(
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
    ): VoiceContinuityReceipt;

    /**
     * @param  list<array{event_id: string, position: int, text: string}>  $finalEventRoster
     */
    public function finalizeUtteranceIntoTurn(
        string $schoolId,
        string $sessionId,
        string $inputKey,
        array $finalEventRoster,
        int $authRevision,
        int $contextRevision,
        bool $isInterim = false,
    ): VoiceContinuityReceipt;

    public function bindBeforeTtsPlayout(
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
    ): VoiceContinuityReceipt;

    /**
     * @param  list<array{start: int, end: int}>  $portions
     */
    public function recordPlayoutPortionOrInterrupt(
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
    ): VoiceContinuityReceipt;

    public function revokeOrCloseVoiceContinuity(
        string $schoolId,
        string $sessionId,
        string $targetKey,
        string $reason,
        int $expectedRevision,
        int $authRevision,
        int $contextRevision,
    ): VoicePlayoutRevokeDecision;
}

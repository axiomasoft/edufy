<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Voice\LiveVoiceContinuityPort;
use AiCore\Contracts\Voice\VoiceContinuityReceipt;
use AiCore\Contracts\Voice\VoicePlayoutRevokeDecision;
use Edufy\Runtime\CapabilityUnavailable;

final class UnavailableLiveVoiceContinuity implements LiveVoiceContinuityPort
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
    ): VoiceContinuityReceipt {
        throw new CapabilityUnavailable('ai.voice.loqum_continuity', 'ai', 'qualified_loqum_stt_tts_and_voice_consent_not_configured');
    }

    public function finalizeUtteranceIntoTurn(
        string $schoolId,
        string $sessionId,
        string $inputKey,
        array $finalEventRoster,
        int $authRevision,
        int $contextRevision,
        bool $isInterim = false,
    ): VoiceContinuityReceipt {
        throw new CapabilityUnavailable('ai.voice.loqum_continuity', 'ai', 'qualified_loqum_stt_tts_and_voice_consent_not_configured');
    }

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
    ): VoiceContinuityReceipt {
        throw new CapabilityUnavailable('ai.voice.loqum_continuity', 'ai', 'qualified_loqum_stt_tts_and_voice_consent_not_configured');
    }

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
    ): VoiceContinuityReceipt {
        throw new CapabilityUnavailable('ai.voice.loqum_continuity', 'ai', 'qualified_loqum_stt_tts_and_voice_consent_not_configured');
    }

    public function revokeOrCloseVoiceContinuity(
        string $schoolId,
        string $sessionId,
        string $targetKey,
        string $reason,
        int $expectedRevision,
        int $authRevision,
        int $contextRevision,
    ): VoicePlayoutRevokeDecision {
        throw new CapabilityUnavailable('ai.voice.loqum_continuity', 'ai', 'qualified_loqum_stt_tts_and_voice_consent_not_configured');
    }
}

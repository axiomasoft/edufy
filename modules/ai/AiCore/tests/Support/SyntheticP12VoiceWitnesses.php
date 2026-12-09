<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AiCore\Contracts\Voice\LiveVoiceContinuityPort;
use AiCore\Contracts\Voice\VoiceContinuityReceipt;
use AiCore\Contracts\Voice\VoicePlayoutRevokeDecision;
use RuntimeException;

/**
 * SYNTHETIC test witness for Loqum 0.3.0 live voice continuity and playout revoke (P12 / I42 / H11).
 */
final class SyntheticP12VoiceWitnesses implements LiveVoiceContinuityPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_LOQUM_VOICE_CONTINUITY_P12_WITNESS';

    /** @var array<string, array<string, mixed>> */
    public array $utterances = [];

    /** @var array<string, string> */
    public array $audioItems = [];

    /** @var array<string, array<string, mixed>> */
    public array $mediaBindings = [];

    /** @var array<string, array<string, mixed>> */
    public array $receipts = [];

    public int $epochSequence = 0;

    public int $turnSequence = 0;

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
        $scopedKey = $sessionId.':'.$inputKey;
        if (isset($this->utterances[$scopedKey])) {
            $existing = $this->utterances[$scopedKey];
            if ($existing['input_item_id'] !== $inputItemId || $existing['audio_hash'] !== $audioHash || $existing['school_id'] !== $schoolId) {
                throw new RuntimeException('utterance_input_key_conflict');
            }

            return new VoiceContinuityReceipt(
                status: $existing['status'],
                sessionId: $sessionId,
                utteranceId: $existing['utterance_id'],
                turnId: $existing['turn_id'],
                bindingKey: null,
                generationEpoch: 0,
                closureRevision: $existing['closure_revision'],
                plannedTranscript: $existing['sealed_text'],
                heardTranscript: null,
                heardCertainty: 'unknown',
                replayed: true,
                witnessKind: self::WITNESS_KIND,
            );
        }

        if (isset($this->audioItems[$inputItemId]) && $this->audioItems[$inputItemId] !== $scopedKey) {
            throw new RuntimeException('audio_item_already_adopted_by_another_key');
        }

        $utteranceId = 'utt_'.substr(hash('sha256', $scopedKey.':'.$audioHash), 0, 16);
        $this->audioItems[$inputItemId] = $scopedKey;
        $this->utterances[$scopedKey] = [
            'school_id' => $schoolId,
            'session_id' => $sessionId,
            'learner_id' => $learnerId,
            'assistant_binding_id' => $assistantBindingId,
            'input_key' => $inputKey,
            'input_item_id' => $inputItemId,
            'audio_hash' => $audioHash,
            'auth_revision' => $authRevision,
            'context_revision' => $contextRevision,
            'utterance_id' => $utteranceId,
            'turn_id' => null,
            'sealed_text' => null,
            'status' => 'admitted',
            'closure_revision' => 0,
            'closed_reason' => null,
        ];

        return new VoiceContinuityReceipt(
            status: 'admitted',
            sessionId: $sessionId,
            utteranceId: $utteranceId,
            turnId: null,
            bindingKey: null,
            generationEpoch: 0,
            closureRevision: 0,
            plannedTranscript: null,
            heardTranscript: null,
            heardCertainty: 'unknown',
            replayed: false,
            witnessKind: self::WITNESS_KIND,
        );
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
        $scopedKey = $sessionId.':'.$inputKey;
        $utt = $this->utterances[$scopedKey] ?? null;
        if ($utt === null || $utt['school_id'] !== $schoolId) {
            throw new RuntimeException('utterance_not_admitted');
        }
        if ($utt['closed_reason'] !== null) {
            throw new RuntimeException('utterance_already_closed');
        }
        if ($utt['auth_revision'] !== $authRevision || $utt['context_revision'] !== $contextRevision) {
            throw new RuntimeException('stale_fence_revision');
        }

        $joinedText = implode(' ', array_map(static fn (array $e): string => trim($e['text']), $finalEventRoster));
        if ($utt['status'] === 'finalized') {
            if ($utt['sealed_text'] !== $joinedText) {
                throw new RuntimeException('immutable_finalization_conflict');
            }

            return new VoiceContinuityReceipt(
                status: 'finalized',
                sessionId: $sessionId,
                utteranceId: $utt['utterance_id'],
                turnId: $utt['turn_id'],
                bindingKey: null,
                generationEpoch: 0,
                closureRevision: $utt['closure_revision'],
                plannedTranscript: $utt['sealed_text'],
                heardTranscript: null,
                heardCertainty: 'unknown',
                replayed: true,
                witnessKind: self::WITNESS_KIND,
            );
        }

        $this->turnSequence++;
        $turnId = 'turn_'.substr(hash('sha256', $schoolId.':'.$sessionId.':'.$utt['utterance_id'].':'.$utt['assistant_binding_id']), 0, 16);
        $this->utterances[$scopedKey]['status'] = 'finalized';
        $this->utterances[$scopedKey]['sealed_text'] = $joinedText;
        $this->utterances[$scopedKey]['turn_id'] = $turnId;

        return new VoiceContinuityReceipt(
            status: 'finalized',
            sessionId: $sessionId,
            utteranceId: $utt['utterance_id'],
            turnId: $turnId,
            bindingKey: null,
            generationEpoch: 0,
            closureRevision: $utt['closure_revision'],
            plannedTranscript: $joinedText,
            heardTranscript: null,
            heardCertainty: 'unknown',
            replayed: false,
            witnessKind: self::WITNESS_KIND,
        );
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
        $scopedBinding = $sessionId.':'.$bindingKey;
        if (isset($this->mediaBindings[$scopedBinding])) {
            $existing = $this->mediaBindings[$scopedBinding];
            if ($existing['response_hash'] !== $responseHash || $existing['response_version'] !== $responseVersion || $existing['duration_ms'] !== $durationMs) {
                throw new RuntimeException('media_binding_body_conflict');
            }

            return new VoiceContinuityReceipt(
                status: $existing['status'],
                sessionId: $sessionId,
                utteranceId: $utteranceId,
                turnId: null,
                bindingKey: $bindingKey,
                generationEpoch: $existing['generation_epoch'],
                closureRevision: $existing['closure_revision'],
                plannedTranscript: $plannedText,
                heardTranscript: null,
                heardCertainty: 'unknown',
                replayed: true,
                witnessKind: self::WITNESS_KIND,
            );
        }

        // Supersede older response versions for the same responseRef
        foreach ($this->mediaBindings as $k => $mb) {
            if ($mb['session_id'] === $sessionId && $mb['response_ref'] === $responseRef) {
                if ($mb['response_version'] === $responseVersion) {
                    throw new RuntimeException('duplicate_response_version_with_different_key');
                }
                if ($mb['response_version'] < $responseVersion && $mb['closed_reason'] === null) {
                    $this->mediaBindings[$k]['status'] = 'closed';
                    $this->mediaBindings[$k]['closed_reason'] = 'response_superseded';
                    $this->mediaBindings[$k]['closure_revision']++;
                }
            }
        }

        $this->epochSequence++;
        $epoch = $this->epochSequence;
        $this->mediaBindings[$scopedBinding] = [
            'school_id' => $schoolId,
            'session_id' => $sessionId,
            'utterance_id' => $utteranceId,
            'binding_key' => $bindingKey,
            'response_ref' => $responseRef,
            'response_version' => $responseVersion,
            'response_hash' => $responseHash,
            'media_item_id' => $mediaItemId,
            'duration_ms' => $durationMs,
            'text_length' => $textLengthCodepoints,
            'planned_text' => $plannedText,
            'generation_epoch' => $epoch,
            'closure_revision' => 0,
            'closed_reason' => null,
            'status' => 'media_bound',
            'last_receipt_revision' => 0,
        ];

        return new VoiceContinuityReceipt(
            status: 'media_bound',
            sessionId: $sessionId,
            utteranceId: $utteranceId,
            turnId: null,
            bindingKey: $bindingKey,
            generationEpoch: $epoch,
            closureRevision: 0,
            plannedTranscript: $plannedText,
            heardTranscript: null,
            heardCertainty: 'unknown',
            replayed: false,
            witnessKind: self::WITNESS_KIND,
        );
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
        $scopedBinding = $sessionId.':'.$bindingKey;
        $mb = $this->mediaBindings[$scopedBinding] ?? null;
        if ($mb === null || ($utteranceId !== null && $mb['utterance_id'] !== $utteranceId)) {
            throw new RuntimeException('media_binding_not_found');
        }
        $scopedReceipt = $sessionId.':'.$receiptKey;
        if (isset($this->receipts[$scopedReceipt])) {
            $existing = $this->receipts[$scopedReceipt];
            if ($existing['binding_key'] !== $bindingKey || $existing['kind'] !== $kind || $existing['portions'] !== $portions) {
                throw new RuntimeException('receipt_key_body_conflict');
            }

            return new VoiceContinuityReceipt(
                status: 'receipt_recorded',
                sessionId: $sessionId,
                utteranceId: $mb['utterance_id'],
                turnId: null,
                bindingKey: $bindingKey,
                generationEpoch: $mb['generation_epoch'],
                closureRevision: $mb['closure_revision'],
                plannedTranscript: $mb['planned_text'],
                heardTranscript: null,
                heardCertainty: 'unknown',
                attestedPortions: $portions,
                interruptedAtMs: $interruptedAtMs,
                replayed: true,
                witnessKind: self::WITNESS_KIND,
            );
        }

        if ($mb['closed_reason'] !== null || $mb['closure_revision'] !== $closureRevision || $mb['generation_epoch'] !== $generationEpoch) {
            throw new RuntimeException('stale_epoch_or_closed_media_binding');
        }
        if ($revision !== $mb['last_receipt_revision'] + 1) {
            throw new RuntimeException('skipped_or_reordered_receipt_revision');
        }

        $this->mediaBindings[$scopedBinding]['last_receipt_revision'] = $revision;
        $this->receipts[$scopedReceipt] = [
            'binding_key' => $bindingKey,
            'kind' => $kind,
            'portions' => $portions,
            'interrupted_at_ms' => $interruptedAtMs,
            'revision' => $revision,
        ];

        return new VoiceContinuityReceipt(
            status: 'receipt_recorded',
            sessionId: $sessionId,
            utteranceId: $mb['utterance_id'],
            turnId: null,
            bindingKey: $bindingKey,
            generationEpoch: $mb['generation_epoch'],
            closureRevision: $mb['closure_revision'],
            plannedTranscript: $mb['planned_text'],
            heardTranscript: null,
            heardCertainty: 'unknown',
            attestedPortions: $portions,
            interruptedAtMs: $interruptedAtMs,
            replayed: false,
            witnessKind: self::WITNESS_KIND,
        );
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
        $scopedKey = $sessionId.':'.$targetKey;
        if (isset($this->utterances[$scopedKey])) {
            $utt = $this->utterances[$scopedKey];
            if ($utt['closed_reason'] !== null) {
                if ($utt['closed_reason'] === $reason && $utt['closure_revision'] === $expectedRevision + 1) {
                    return new VoicePlayoutRevokeDecision(
                        revoked: true,
                        sessionId: $sessionId,
                        targetKey: $targetKey,
                        reason: $reason,
                        closureRevision: $utt['closure_revision'],
                        suppressedTail: true,
                        textFallbackRetained: true,
                        preservedActionEffects: true,
                        replayed: true,
                        witnessKind: self::WITNESS_KIND,
                    );
                }
                throw new RuntimeException('conflicting_utterance_closure');
            }
            if ($utt['closure_revision'] !== $expectedRevision) {
                throw new RuntimeException('expected_revision_mismatch');
            }
            $this->utterances[$scopedKey]['closure_revision']++;
            $this->utterances[$scopedKey]['closed_reason'] = $reason;
            $this->utterances[$scopedKey]['status'] = 'closed';

            // Atomically close open derived media bindings
            foreach ($this->mediaBindings as $mk => $mb) {
                if ($mb['session_id'] === $sessionId && $mb['utterance_id'] === $utt['utterance_id'] && $mb['closed_reason'] === null) {
                    $this->mediaBindings[$mk]['closure_revision']++;
                    $this->mediaBindings[$mk]['closed_reason'] = 'source_revoked';
                    $this->mediaBindings[$mk]['status'] = 'closed';
                }
            }

            return new VoicePlayoutRevokeDecision(
                revoked: true,
                sessionId: $sessionId,
                targetKey: $targetKey,
                reason: $reason,
                closureRevision: $this->utterances[$scopedKey]['closure_revision'],
                suppressedTail: true,
                textFallbackRetained: true,
                preservedActionEffects: true,
                replayed: false,
                witnessKind: self::WITNESS_KIND,
            );
        }

        if (isset($this->mediaBindings[$scopedKey])) {
            $mb = $this->mediaBindings[$scopedKey];
            if ($mb['closed_reason'] !== null) {
                if ($mb['closed_reason'] === $reason && $mb['closure_revision'] === $expectedRevision + 1) {
                    return new VoicePlayoutRevokeDecision(
                        revoked: true,
                        sessionId: $sessionId,
                        targetKey: $targetKey,
                        reason: $reason,
                        closureRevision: $mb['closure_revision'],
                        suppressedTail: true,
                        textFallbackRetained: true,
                        preservedActionEffects: true,
                        replayed: true,
                        witnessKind: self::WITNESS_KIND,
                    );
                }
                throw new RuntimeException('conflicting_media_closure');
            }
            if ($mb['closure_revision'] !== $expectedRevision) {
                throw new RuntimeException('expected_revision_mismatch');
            }
            $this->mediaBindings[$scopedKey]['closure_revision']++;
            $this->mediaBindings[$scopedKey]['closed_reason'] = $reason;
            $this->mediaBindings[$scopedKey]['status'] = 'closed';

            return new VoicePlayoutRevokeDecision(
                revoked: true,
                sessionId: $sessionId,
                targetKey: $targetKey,
                reason: $reason,
                closureRevision: $this->mediaBindings[$scopedKey]['closure_revision'],
                suppressedTail: true,
                textFallbackRetained: true,
                preservedActionEffects: true,
                replayed: false,
                witnessKind: self::WITNESS_KIND,
            );
        }

        throw new RuntimeException('voice_target_not_found_for_closure');
    }
}

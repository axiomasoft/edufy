<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Workspace\StudentActorProof;
use App\Workspace\StudentVoiceContinuityRelayPort;

require_once dirname(__DIR__, 2).'/src/Workspace/Core/bootstrap.php';

/**
 * SYNTHETIC test witness for Student BFF live voice continuity and playout revoke (P12 / I42 / H11).
 */
final class SyntheticStudentVoiceContinuityRelay implements StudentVoiceContinuityRelayPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_STUDENT_VOICE_CONTINUITY_P12_WITNESS';

    /** @var array<string, array{learner_id: string, school_id: string, personal_consent: bool, voice_consent: bool}> */
    public array $actors = [];

    /** @var array<string, array<string, mixed>> */
    public array $sessions = [];

    /** @var array<string, array<string, mixed>> */
    public array $utterances = [];

    /** @var array<string, array<string, mixed>> */
    public array $operations = [];

    public function authorizeActor(
        string $credential,
        string $learnerId,
        string $schoolId,
        bool $personalConsent = true,
        bool $voiceConsent = true,
    ): void {
        $this->actors[$credential] = [
            'learner_id' => $learnerId,
            'school_id' => $schoolId,
            'personal_consent' => $personalConsent,
            'voice_consent' => $voiceConsent,
        ];
    }

    public function seedSession(string $sessionId, string $learnerId, string $schoolId): void
    {
        $this->sessions[$sessionId] = [
            'session_id' => $sessionId,
            'learner_id' => $learnerId,
            'school_id' => $schoolId,
            'closure_revision' => 0,
            'revoked' => false,
        ];
    }

    public function submitVoiceUtterance(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array {
        $actor = $this->actors[$proof->credential] ?? null;
        if ($actor === null) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }
        if (! $actor['personal_consent'] || ! $actor['voice_consent']) {
            return [
                'status' => 403,
                'body' => [
                    'state' => 'consent_revoked',
                    'reason' => ! $actor['voice_consent'] ? 'voice_processing_consent_required' : 'personal_data_consent_required',
                    'text_fallback_available' => $actor['personal_consent'],
                ],
            ];
        }
        $session = $this->sessions[$sessionId] ?? null;
        if ($session === null || $session['learner_id'] !== $actor['learner_id'] || $session['school_id'] !== $payload['school_id']) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'foreign_or_missing_session']];
        }

        if (isset($this->operations[$operationId])) {
            $op = $this->operations[$operationId];
            if ($op['digest'] !== $bodyDigest) {
                return ['status' => 409, 'body' => ['state' => 'conflict', 'reason' => 'operation_digest_mismatch']];
            }
            $body = $op['body'];
            $body['replayed'] = true;

            return ['status' => 200, 'body' => $body];
        }

        $inputKey = $payload['input_key'];
        $scopedInput = $sessionId.':'.$inputKey;
        if (isset($this->utterances[$scopedInput])) {
            $existing = $this->utterances[$scopedInput];
            if ($existing['audio_hash'] !== $payload['audio_hash'] || $existing['input_item_id'] !== $payload['input_item_id']) {
                return ['status' => 409, 'body' => ['state' => 'conflict', 'reason' => 'input_key_rebind_rejected']];
            }
            $body = $existing['response_body'];
            $body['replayed'] = true;

            return ['status' => 200, 'body' => $body];
        }

        $texts = array_map(static fn (array $s): string => trim((string) ($s['text'] ?? '')), $payload['final_segments']);
        $studentTranscript = implode(' ', $texts);
        $utteranceId = 'utt_'.substr(hash('sha256', $scopedInput), 0, 12);
        $turnId = 'turn_'.substr(hash('sha256', $sessionId.':'.$utteranceId), 0, 12);
        $plannedReply = 'Объяснение тьютора (аудио+текст): '.$studentTranscript;

        $body = [
            'state' => 'voice_turn_completed',
            'session_id' => $sessionId,
            'operation_id' => $operationId,
            'utterance_id' => $utteranceId,
            'turn_id' => $turnId,
            'student_transcript' => $studentTranscript,
            'planned_reply_text' => $plannedReply,
            'heard_text' => null,
            'heard_certainty' => 'unknown',
            'binding_key' => 'bind_'.$utteranceId,
            'generation_epoch' => 1,
            'closure_revision' => 0,
            'attested_played_ms' => [],
            'interrupted_at_ms' => null,
            'replayed' => false,
            'witness' => self::WITNESS_KIND,
        ];

        $this->utterances[$scopedInput] = [
            'utterance_id' => $utteranceId,
            'turn_id' => $turnId,
            'audio_hash' => $payload['audio_hash'],
            'input_item_id' => $payload['input_item_id'],
            'planned_reply_text' => $plannedReply,
            'binding_key' => 'bind_'.$utteranceId,
            'generation_epoch' => 1,
            'closure_revision' => 0,
            'attested_played_ms' => [],
            'interrupted_at_ms' => null,
            'revoked' => false,
            'revoke_reason' => null,
            'response_body' => $body,
        ];
        $this->operations[$operationId] = ['digest' => $bodyDigest, 'body' => $body];

        return ['status' => 200, 'body' => $body];
    }

    public function reportPlayoutOrInterrupt(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array {
        $actor = $this->actors[$proof->credential] ?? null;
        if ($actor === null) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }
        $utteranceKey = null;
        foreach ($this->utterances as $k => $u) {
            if (str_starts_with($k, $sessionId.':') && $u['utterance_id'] === $payload['utterance_id']) {
                $utteranceKey = $k;
                break;
            }
        }
        if ($utteranceKey === null) {
            return ['status' => 404, 'body' => ['state' => 'not_found', 'reason' => 'utterance_not_found']];
        }
        $utt = $this->utterances[$utteranceKey];
        if ($utt['revoked']) {
            return ['status' => 409, 'body' => ['state' => 'conflict', 'reason' => 'media_binding_already_closed']];
        }

        // Validate portions do not exceed interrupted_at_ms
        $interruptedAt = $payload['interrupted_at_ms'];
        foreach ($payload['portions'] as $p) {
            if ($interruptedAt !== null && ($p['end'] ?? 0) > $interruptedAt) {
                return ['status' => 422, 'body' => ['state' => 'invalid_input', 'reason' => 'portion_exceeds_interrupted_at_ms']];
            }
        }

        $this->utterances[$utteranceKey]['attested_played_ms'] = $payload['portions'];
        $this->utterances[$utteranceKey]['interrupted_at_ms'] = $interruptedAt;

        return [
            'status' => 200,
            'body' => [
                'state' => $payload['kind'] === 'interrupted' ? 'playout_interrupted' : 'playout_recorded',
                'session_id' => $sessionId,
                'utterance_id' => $utt['utterance_id'],
                'binding_key' => $utt['binding_key'],
                'planned_reply_text' => $utt['planned_reply_text'],
                'heard_text' => null,
                'heard_certainty' => 'unknown',
                'attested_played_ms' => $payload['portions'],
                'interrupted_at_ms' => $interruptedAt,
                'witness' => self::WITNESS_KIND,
            ],
        ];
    }

    public function revokeVoiceContinuity(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array {
        $actor = $this->actors[$proof->credential] ?? null;
        if ($actor === null) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }
        $targetKey = $payload['target_key'];
        $scopedKey = $sessionId.':'.$targetKey;
        if (! isset($this->utterances[$scopedKey])) {
            return ['status' => 404, 'body' => ['state' => 'not_found', 'reason' => 'target_not_found']];
        }
        $utt = $this->utterances[$scopedKey];
        if ($utt['closure_revision'] !== $payload['expected_revision']) {
            return ['status' => 409, 'body' => ['state' => 'conflict', 'reason' => 'closure_revision_mismatch']];
        }

        $this->utterances[$scopedKey]['closure_revision']++;
        $this->utterances[$scopedKey]['revoked'] = true;
        $this->utterances[$scopedKey]['revoke_reason'] = $payload['reason'];

        return [
            'status' => 200,
            'body' => [
                'state' => 'voice_continuity_revoked',
                'session_id' => $sessionId,
                'target_key' => $targetKey,
                'reason' => $payload['reason'],
                'closure_revision' => $this->utterances[$scopedKey]['closure_revision'],
                'suppressed_tail' => true,
                'text_fallback_retained' => true,
                'heard_text' => null,
                'heard_certainty' => 'unknown',
                'witness' => self::WITNESS_KIND,
            ],
        ];
    }

    public function readVoiceTranscriptProjection(
        StudentActorProof $proof,
        string $sessionId,
    ): array {
        $actor = $this->actors[$proof->credential] ?? null;
        if ($actor === null) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }
        $items = [];
        foreach ($this->utterances as $k => $u) {
            if (str_starts_with($k, $sessionId.':')) {
                $items[] = [
                    'utterance_id' => $u['utterance_id'],
                    'turn_id' => $u['turn_id'],
                    'planned_reply_text' => $u['planned_reply_text'],
                    'heard_text' => null,
                    'heard_certainty' => 'unknown',
                    'attested_played_ms' => $u['attested_played_ms'],
                    'interrupted_at_ms' => $u['interrupted_at_ms'],
                    'revoked' => $u['revoked'],
                    'revoke_reason' => $u['revoke_reason'],
                    'closure_revision' => $u['closure_revision'],
                ];
            }
        }

        return [
            'status' => 200,
            'body' => [
                'state' => 'ready',
                'session_id' => $sessionId,
                'heard_text' => null,
                'heard_certainty' => 'unknown',
                'utterances' => $items,
                'witness' => self::WITNESS_KIND,
            ],
        ];
    }
}

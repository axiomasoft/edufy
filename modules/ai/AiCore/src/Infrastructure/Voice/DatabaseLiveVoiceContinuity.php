<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Voice;

use AiCore\Contracts\Voice\LiveVoiceContinuityPort;
use AiCore\Contracts\Voice\VoiceContinuityReceipt;
use AiCore\Contracts\Voice\VoicePlayoutRevokeDecision;
use AiCore\Contracts\VoiceSessionHandle;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use Closure;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Persists voice turns and media fences with their owning, school-scoped learning session. */
final readonly class DatabaseLiveVoiceContinuity implements LiveVoiceContinuityPort
{
    public function __construct(private VoiceSessionPort $voice) {}

    public function admitVoiceUtterance(
        string $schoolId, string $sessionId, string $learnerId, string $assistantBindingId, string $inputKey,
        string $inputItemId, string $audioHash, int $authRevision, int $contextRevision, string $consentRef,
        bool $voiceConsentGranted = true,
    ): VoiceContinuityReceipt {
        return $this->change($schoolId, $sessionId, $contextRevision, function (AiSession $session, array &$state) use (
            $learnerId, $assistantBindingId, $inputKey, $inputItemId, $audioHash, $authRevision, $contextRevision,
            $consentRef, $voiceConsentGranted,
        ): VoiceContinuityReceipt {
            $this->active($session, $state);
            if (! $voiceConsentGranted || $session->student_id !== $learnerId) {
                throw new WireException(ErrorCode::Forbidden);
            }
            $key = hash('sha256', $inputKey);
            $evidence = [$assistantBindingId, $inputItemId, $audioHash, $authRevision, $contextRevision, $consentRef];
            $existing = $state['utterances'][$key] ?? null;
            if ($existing !== null) {
                if ($existing['evidence'] !== $evidence || isset($existing['closed_reason'])) {
                    throw new WireException(ErrorCode::Conflict);
                }

                return $this->utteranceReceipt($session, $existing, replayed: true);
            }
            $itemKey = hash('sha256', $inputItemId);
            if (isset($state['audio_items'][$itemKey])) {
                throw new WireException(ErrorCode::Conflict);
            }
            $state['audio_items'][$itemKey] = $key;
            $state['provider_session'] = $assistantBindingId;
            $utterance = $state['utterances'][$key] = [
                'id' => (string) Str::uuid7(), 'evidence' => $evidence, 'auth_revision' => $authRevision,
                'context_revision' => $contextRevision, 'closure_revision' => 0,
            ];

            return $this->utteranceReceipt($session, $utterance);
        });
    }

    public function finalizeUtteranceIntoTurn(
        string $schoolId, string $sessionId, string $inputKey, array $finalEventRoster, int $authRevision,
        int $contextRevision, bool $isInterim = false,
    ): VoiceContinuityReceipt {
        if ($isInterim) {
            throw new WireException(ErrorCode::Invalid);
        }

        return $this->change($schoolId, $sessionId, $contextRevision, function (AiSession $session, array &$state) use (
            $inputKey, $finalEventRoster, $authRevision, $contextRevision,
        ): VoiceContinuityReceipt {
            $this->active($session, $state);
            $key = hash('sha256', $inputKey);
            $utterance = $state['utterances'][$key] ?? throw new WireException(ErrorCode::NotFound);
            $this->current($utterance, $authRevision, $contextRevision);
            $digest = $this->digest(array_map(static fn (array $event): array => [
                $event['event_id'], $event['position'], $event['text'],
            ], $finalEventRoster));
            $replayed = isset($utterance['turn_id']);
            if ($replayed) {
                if ($utterance['final_digest'] !== $digest) {
                    throw new WireException(ErrorCode::Conflict);
                }
            } else {
                $utterance['turn_id'] = (string) Str::uuid7();
                $utterance['final_digest'] = $digest;
                $utterance['text'] = implode(' ', array_map(static fn (array $event): string => trim($event['text']), $finalEventRoster));
                $state['utterances'][$key] = $utterance;
            }

            // A retry can also encounter a turn finalized before initial bindings were persisted.
            $binding = $replayed ? array_find(array_reverse($state['bindings']),
                static fn (array $candidate): bool => $candidate['utterance_id'] === $utterance['id']) : null;
            if ($binding === null) {
                // Reserve the first media generation before its TTS output metadata is available.
                $binding = $this->createBinding($state, $utterance, 'bind_'.$utterance['id'], [
                    'response_ref' => $utterance['turn_id'], 'response_version' => 0, 'digest' => null,
                    'duration_ms' => null, 'text_length' => null, 'planned_text' => null,
                ]);
            }
            $this->current($binding, $authRevision, $contextRevision);

            return $this->utteranceReceipt($session, $utterance, $replayed, $binding);
        });
    }

    public function bindBeforeTtsPlayout(
        string $schoolId, string $sessionId, string $utteranceId, string $bindingKey, string $responseRef,
        int $responseVersion, string $responseHash, string $mediaItemId, int $durationMs, int $textLengthCodepoints,
        string $plannedText, int $authRevision, int $contextRevision,
    ): VoiceContinuityReceipt {
        return $this->change($schoolId, $sessionId, $contextRevision, function (AiSession $session, array &$state) use (
            $utteranceId, $bindingKey, $responseRef, $responseVersion, $responseHash, $mediaItemId, $durationMs,
            $textLengthCodepoints, $plannedText, $authRevision, $contextRevision,
        ): VoiceContinuityReceipt {
            $this->active($session, $state);
            $utterances = array_column($state['utterances'], null, 'id');
            $utterance = $utterances[$utteranceId] ?? throw new WireException(ErrorCode::NotFound);
            $this->current($utterance, $authRevision, $contextRevision);
            if (! isset($utterance['turn_id'])) {
                throw new WireException(ErrorCode::Conflict);
            }
            $key = hash('sha256', $bindingKey);
            $digest = $this->digest([$utteranceId, $responseRef, $responseVersion, $responseHash, $mediaItemId,
                $durationMs, $textLengthCodepoints, $plannedText, $authRevision, $contextRevision]);
            $binding = $state['bindings'][$key] ?? null;
            if ($binding !== null) {
                if ($binding['digest'] !== $digest || isset($binding['closed_reason'])) {
                    throw new WireException(ErrorCode::Conflict);
                }

                return $this->mediaReceipt($session, $binding, 'media_bound', replayed: true);
            }
            foreach ($state['bindings'] as $oldKey => $old) {
                $initial = $old['response_version'] === 0 && $old['utterance_id'] === $utteranceId;
                if (! $initial && $old['response_ref'] !== $responseRef) {
                    continue;
                }
                if ($old['response_version'] >= $responseVersion) {
                    throw new WireException(ErrorCode::Conflict);
                }
                if (! isset($old['closed_reason'])) {
                    $state['bindings'][$oldKey] = $this->closeRecord($old, 'response_superseded');
                }
            }
            $binding = $this->createBinding($state, $utterance, $bindingKey, [
                'digest' => $digest, 'response_ref' => $responseRef, 'response_version' => $responseVersion,
                'duration_ms' => $durationMs, 'text_length' => $textLengthCodepoints, 'planned_text' => $plannedText,
            ]);

            return $this->mediaReceipt($session, $binding, 'media_bound');
        });
    }

    public function recordPlayoutPortionOrInterrupt(
        string $schoolId, string $sessionId, string $bindingKey, string $receiptKey, string $kind, array $portions,
        ?int $interruptedAtMs, int $generationEpoch, int $closureRevision, int $revision, int $authRevision,
        int $contextRevision, ?string $utteranceId = null,
    ): VoiceContinuityReceipt {
        return $this->change($schoolId, $sessionId, $contextRevision, function (AiSession $session, array &$state) use (
            $bindingKey, $receiptKey, $kind, $portions, $interruptedAtMs, $generationEpoch, $closureRevision, $revision,
            $authRevision, $contextRevision, $utteranceId,
        ): VoiceContinuityReceipt {
            $key = hash('sha256', $bindingKey);
            $binding = $state['bindings'][$key] ?? throw new WireException(ErrorCode::NotFound);
            if ($utteranceId !== null && $binding['utterance_id'] !== $utteranceId) {
                throw new WireException(ErrorCode::NotFound);
            }
            $receiptKey = hash('sha256', $receiptKey);
            $ranges = array_map(static fn (array $range): array => [$range['start'], $range['end']], $portions);
            $digest = $this->digest([$key, $kind, $ranges, $interruptedAtMs, $generationEpoch, $closureRevision, $revision,
                $authRevision, $contextRevision]);
            if (isset($state['receipts'][$receiptKey])) {
                if ($state['receipts'][$receiptKey] !== $digest) {
                    throw new WireException(ErrorCode::Conflict);
                }

                return $this->mediaReceipt($session, $binding, 'receipt_recorded', $portions, $interruptedAtMs, replayed: true);
            }
            $this->active($session, $state);
            // Browser playout carries a media epoch and closure fence. An explicit auth revision is an additional fence.
            $this->current($binding, $authRevision === 0 ? $binding['auth_revision'] : $authRevision, $contextRevision);
            if ($binding['epoch'] !== $generationEpoch || $binding['closure_revision'] !== $closureRevision
                || $revision !== $binding['receipt_revision'] + 1 || isset($binding['interrupted_at_ms'])) {
                throw new WireException(ErrorCode::StaleRevision);
            }
            // Until TTS supplies exact bounds, limit client testimony to the protocol's media limits.
            $bound = $kind === 'displayed' ? ($binding['text_length'] ?? 65_536) : ($binding['duration_ms'] ?? 3_600_000);
            if (($interruptedAtMs ?? 0) > $bound || array_any($portions, static fn (array $range): bool => $range['end'] > $bound)) {
                throw new WireException(ErrorCode::Invalid);
            }
            $binding['receipt_revision'] = $revision;
            if ($kind === 'interrupted') {
                $binding['interrupted_at_ms'] = $interruptedAtMs;
            }
            $state['bindings'][$key] = $binding;
            $state['receipts'][$receiptKey] = $digest;

            return $this->mediaReceipt($session, $binding, 'receipt_recorded', $portions, $interruptedAtMs);
        });
    }

    public function revokeOrCloseVoiceContinuity(
        string $schoolId, string $sessionId, string $targetKey, string $reason, int $expectedRevision,
        int $authRevision, int $contextRevision,
    ): VoicePlayoutRevokeDecision {
        [$decision, $handle] = $this->change($schoolId, $sessionId, $contextRevision, function (AiSession $session, array &$state) use (
            $targetKey, $reason, $expectedRevision, $authRevision, $contextRevision,
        ): array {
            $key = hash('sha256', $targetKey);
            $collection = isset($state['bindings'][$key]) ? 'bindings' : 'utterances';
            if ($collection === 'utterances' && ! isset($state['utterances'][$key])) {
                foreach ($state['utterances'] as $input => $utterance) {
                    if ($utterance['id'] === $targetKey) {
                        $key = $input;
                        break;
                    }
                }
            }
            $wholeSession = in_array($reason, ['consent_withdrawn', 'session_closed'], true);
            $record = $state[$collection][$key] ?? null;
            if ($wholeSession && $targetKey === $session->id) {
                $collection = 'session';
                $record = $state['session'] ?? ['closure_revision' => 0];
            }
            if ($record === null) {
                throw new WireException(ErrorCode::NotFound);
            }
            if ($authRevision !== 0 && ($record['auth_revision'] ?? $authRevision) !== $authRevision) {
                throw new WireException(ErrorCode::StaleRevision);
            }
            if (! $wholeSession && $record['context_revision'] !== $contextRevision) {
                throw new WireException(ErrorCode::StaleRevision);
            }
            $replayed = ($record['closed_reason'] ?? null) === $reason && $record['closure_revision'] === $expectedRevision + 1;
            if (! $replayed && (isset($record['closed_reason']) || $record['closure_revision'] !== $expectedRevision)) {
                throw new WireException(ErrorCode::StaleRevision);
            }
            if (! $replayed) {
                $record = $this->closeRecord($record, $reason);
                if ($collection === 'session') {
                    $state['session'] = $record;
                } else {
                    $state[$collection][$key] = $record;
                }
                foreach ($state['bindings'] as $id => $binding) {
                    if (! isset($binding['closed_reason']) && ($wholeSession || ($collection === 'utterances'
                        && $binding['utterance_id'] === $record['id']))) {
                        $state['bindings'][$id] = $this->closeRecord($binding, $reason);
                    }
                }
            }
            $handle = null;
            if ($wholeSession) {
                $state['session'] ??= $this->closeRecord(['closure_revision' => 0], $reason);
                if (isset($state['provider_session'])) {
                    $handle = new VoiceSessionHandle($state['provider_session'],
                        (new VoiceSessionRequest($session->id, $session->student_id, $session->kb_topic_id, $session->cnt_module_id))->hostContext());
                }
            }

            return [new VoicePlayoutRevokeDecision(true, $session->id, $targetKey, $reason, $record['closure_revision'],
                suppressedTail: true, textFallbackRetained: true, preservedActionEffects: true, replayed: $replayed), $handle];
        });
        if ($handle !== null) {
            $this->voice->close($handle);
        }

        return $decision;
    }

    private function change(string $schoolId, string $sessionId, int $contextRevision, Closure $work): mixed
    {
        return DB::transaction(function () use ($schoolId, $sessionId, $contextRevision, $work): mixed {
            $session = AiSession::query()->where('ai_sessions.school_id', $schoolId)->whereKey($sessionId)->lockForUpdate()->first()
                ?? throw new WireException(ErrorCode::NotFound);
            if ($session->learning_context_revision !== $contextRevision) {
                throw new WireException(ErrorCode::StaleRevision);
            }
            $before = $state = $session->voice_continuity ?? ['epoch' => 0, 'utterances' => [], 'audio_items' => [], 'bindings' => [], 'receipts' => []];
            $result = $work($session, $state);
            if ($state !== $before) {
                $session->forceFill(['voice_continuity' => $state])->save();
            }

            return $result;
        });
    }

    private function active(AiSession $session, array $state): void
    {
        if ($session->status !== AiSessionStatus::Active || $session->closure_operation_id !== null || isset($state['session'])) {
            throw new WireException(ErrorCode::Conflict);
        }
    }

    private function current(array $record, int $authRevision, int $contextRevision): void
    {
        if (isset($record['closed_reason']) || $record['auth_revision'] !== $authRevision || $record['context_revision'] !== $contextRevision) {
            throw new WireException(ErrorCode::StaleRevision);
        }
    }

    private function createBinding(array &$state, array $utterance, string $bindingKey, array $media): array
    {
        return $state['bindings'][hash('sha256', $bindingKey)] = [
            'key' => $bindingKey, 'utterance_id' => $utterance['id'], 'turn_id' => $utterance['turn_id'],
            'epoch' => ++$state['epoch'], 'auth_revision' => $utterance['auth_revision'],
            'context_revision' => $utterance['context_revision'], 'closure_revision' => 0, 'receipt_revision' => 0,
            ...$media,
        ];
    }

    private function closeRecord(array $record, string $reason): array
    {
        return [...$record, 'closed_reason' => $reason, 'closure_revision' => $record['closure_revision'] + 1];
    }

    private function digest(array $fields): string
    {
        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
    }

    private function utteranceReceipt(AiSession $session, array $utterance, bool $replayed = false, ?array $binding = null): VoiceContinuityReceipt
    {
        return new VoiceContinuityReceipt(isset($utterance['turn_id']) ? 'finalized' : 'admitted', $session->id, $utterance['id'],
            $utterance['turn_id'] ?? null, $binding['key'] ?? null, $binding['epoch'] ?? 0, $binding['closure_revision'] ?? $utterance['closure_revision'],
            $utterance['text'] ?? null, null, 'unknown',
            replayed: $replayed);
    }

    private function mediaReceipt(
        AiSession $session, array $binding, string $status, array $portions = [], ?int $offset = null, bool $replayed = false,
    ): VoiceContinuityReceipt {
        return new VoiceContinuityReceipt($status, $session->id, $binding['utterance_id'], $binding['turn_id'], $binding['key'],
            $binding['epoch'], $binding['closure_revision'], $binding['planned_text'], null, 'unknown', $portions, $offset, $replayed);
    }
}

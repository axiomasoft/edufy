<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Voice;

use AgenTools\Schema\Canonicalizer;
use AiCore\Contracts\Voice\LiveVoiceContinuityPort;
use AiCore\Contracts\Voice\VoiceContinuityReceipt;
use AiCore\Contracts\Voice\VoicePlayoutRevokeDecision;
use AiCore\Contracts\VoiceSessionHandle;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Infrastructure\Voice\Drivers\LoqumVoiceSessionDriver;
use Closure;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Normalizer;

/** Persists voice turns and media fences with their owning, school-scoped learning session. */
final readonly class DatabaseLiveVoiceContinuity implements LiveVoiceContinuityPort
{
    public function __construct(private VoiceSessionPort $voice) {}

    public function admitVoiceUtterance(
        string $schoolId, string $sessionId, string $learnerId, string $assistantBindingId, string $inputKey,
        string $inputItemId, string $audioHash, int $authRevision, int $contextRevision, string $consentRef,
        bool $voiceConsentGranted = true,
    ): VoiceContinuityReceipt {
        [$receipt, $stream] = $this->change($schoolId, $sessionId, $contextRevision, function (AiSession $session, array &$state) use (
            $learnerId, $assistantBindingId, $inputKey, $inputItemId, $audioHash, $authRevision, $contextRevision,
            $consentRef, $voiceConsentGranted,
        ): array {
            $this->active($session, $state);
            if (! $voiceConsentGranted || $session->student_id !== $learnerId
                || ($this->voice instanceof LoqumVoiceSessionDriver && (! isset($state['capabilities_digest'], $state['media_epoch'])
                    || ($state['provider_session'] ?? null) !== $assistantBindingId))) {
                throw new WireException(ErrorCode::Forbidden);
            }
            $key = hash('sha256', $inputKey);
            $evidence = [$assistantBindingId, $inputItemId, $audioHash, $authRevision, $contextRevision, $consentRef];
            $existing = $state['utterances'][$key] ?? null;
            if ($existing !== null) {
                if ($existing['evidence'] !== $evidence || isset($existing['closed_reason'])) {
                    throw new WireException(ErrorCode::Conflict);
                }

                return [$this->utteranceReceipt($session, $existing, replayed: true),
                    isset($existing['turn_id']) ? null : ($existing['stream'] ?? null)];
            }
            $itemKey = hash('sha256', $inputItemId);
            if (isset($state['audio_items'][$itemKey])) {
                throw new WireException(ErrorCode::Conflict);
            }
            $state['audio_items'][$itemKey] = $key;
            $state['provider_session'] = $assistantBindingId;
            $id = (string) Str::uuid7();
            $stream = $this->voice instanceof LoqumVoiceSessionDriver ? [
                'binding_key' => 'bind_'.$id, 'media_epoch' => $state['media_epoch'],
                'auth_revision' => $authRevision, 'context_revision' => $contextRevision,
                'open_deadline_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 60),
            ] : null;
            $utterance = $state['utterances'][$key] = [
                'id' => $id, 'stream' => $stream, 'evidence' => $evidence, 'auth_revision' => $authRevision,
                'context_revision' => $contextRevision, 'closure_revision' => 0,
            ];

            return [$this->utteranceReceipt($session, $utterance), $stream];
        });
        if ($stream !== null && $this->voice instanceof LoqumVoiceSessionDriver) {
            $this->voice->openLiveStream($assistantBindingId, $inputKey, $stream);
        }

        return $receipt;
    }

    /** @param list<array{event_id: string, position: int, text: string}>|array<string, mixed> $finalEventRoster Legacy events or a voice/1 UtteranceView. */
    public function finalizeUtteranceIntoTurn(
        string $schoolId, string $sessionId, string $inputKey, array $finalEventRoster, int $authRevision,
        int $contextRevision, bool $isInterim = false,
    ): VoiceContinuityReceipt {
        if ($isInterim) {
            throw new WireException(ErrorCode::Invalid);
        }

        $view = $finalEventRoster;
        $handle = null;
        if ($this->voice instanceof LoqumVoiceSessionDriver && array_is_list($view)) {
            // The coordinator still supplies legacy event IDs. Only the worker can finalize a live stream.
            [$handle, $stream] = $this->change($schoolId, $sessionId, $contextRevision, function (AiSession $session, array $state) use (
                $inputKey, $authRevision, $contextRevision,
            ): array {
                $this->active($session, $state);
                $utterance = $state['utterances'][hash('sha256', $inputKey)] ?? throw new WireException(ErrorCode::NotFound);
                $this->current($utterance, $authRevision, $contextRevision);

                return [$this->handle($session, $state), $utterance['stream']];
            });
            $view = $this->voice->openLiveStream($handle->externalSessionId, $inputKey, $stream);
        }
        if (array_is_list($view) && ! ($this->voice instanceof LoqumVoiceSessionDriver)) {
            $digest = $this->digest(array_map(static fn (array $event): array => [
                $event['event_id'], $event['position'], $event['text'],
            ], $view));
            $text = implode(' ', array_map(static fn (array $event): string => trim($event['text']), $view));
        } else {
            if (($view['input_key'] ?? $inputKey) !== $inputKey) {
                throw new WireException(ErrorCode::Conflict);
            }
            $reason = $view['close_reason'] ?? $view['closure_reason'] ?? null;
            if (is_string($reason)) {
                $this->revokeOrCloseVoiceContinuity($schoolId, $sessionId, $inputKey, $reason, 0, $authRevision, $contextRevision);
                throw new WireException(ErrorCode::Conflict);
            }
            [$digest, $text] = $this->verifiedTranscript($view);
        }

        $receipt = $this->change($schoolId, $sessionId, $contextRevision, function (AiSession $session, array &$state) use (
            $inputKey, $digest, $text, $authRevision, $contextRevision,
        ): VoiceContinuityReceipt {
            $this->active($session, $state);
            $key = hash('sha256', $inputKey);
            $utterance = $state['utterances'][$key] ?? throw new WireException(ErrorCode::NotFound);
            $this->current($utterance, $authRevision, $contextRevision);
            $replayed = isset($utterance['turn_id']);
            if ($replayed) {
                if ($utterance['final_digest'] !== $digest) {
                    throw new WireException(ErrorCode::Conflict);
                }
            } else {
                $utterance['turn_id'] = (string) Str::uuid7();
                $utterance['final_digest'] = $digest;
                $utterance['text'] = $text;
                $state['utterances'][$key] = $utterance;
            }

            // A retry can also encounter a turn finalized before initial bindings were persisted.
            $binding = $replayed ? array_find(array_reverse($state['bindings']),
                static fn (array $candidate): bool => $candidate['utterance_id'] === $utterance['id']) : null;
            if ($binding === null) {
                // A reservation identifies the turn. Only speak starts a generation.
                $binding = $this->createBinding($state, $utterance, 'bind_'.$utterance['id'], [
                    'response_ref' => $utterance['turn_id'], 'response_version' => 0, 'digest' => null,
                    'duration_ms' => null, 'text_length' => null, 'planned_text' => null,
                ]);
            }
            $this->current($binding, $authRevision, $contextRevision);

            return $this->utteranceReceipt($session, $utterance, $replayed, $binding);
        });
        if ($handle !== null && ! $receipt->replayed && $this->voice instanceof LoqumVoiceSessionDriver) {
            $this->voice->transcript($handle, $text);
        }

        return $receipt;
    }

    private function verifiedTranscript(array $view): array
    {
        $segments = $view['segments'] ?? null;
        if (($view['hash_profile'] ?? null) !== 'rfc8785-v1' || ! is_string($view['segments_digest'] ?? null)
            || ! is_array($segments) || ! array_is_list($segments) || $segments === [] || count($segments) > 256) {
            throw new WireException(ErrorCode::Invalid);
        }
        $seen = $tuples = [];
        foreach ($segments as $position => $segment) {
            $id = $segment['segment_id'] ?? null;
            $text = $segment['text'] ?? null;
            if (! is_string($id) || trim($id) === '' || isset($seen[$id]) || ($segment['position'] ?? null) !== $position
                || ! is_string($text) || trim($text) === '' || ($normalized = Normalizer::normalize($text, Normalizer::FORM_C)) === false) {
                throw new WireException(ErrorCode::Invalid);
            }
            $seen[$id] = true;
            $tuples[] = [$id, $position, $normalized];
        }
        $digest = 'sha-256:'.hash('sha256', (new Canonicalizer())->canonicalize($tuples));
        if (! hash_equals($digest, $view['segments_digest'])) {
            throw new WireException(ErrorCode::Conflict);
        }

        return [$digest, implode(' ', array_column($tuples, 2))];
    }

    public function bindBeforeTtsPlayout(
        string $schoolId, string $sessionId, string $utteranceId, string $bindingKey, string $responseRef,
        int $responseVersion, string $responseHash, string $mediaItemId, int $durationMs, int $textLengthCodepoints,
        string $plannedText, int $authRevision, int $contextRevision,
    ): VoiceContinuityReceipt {
        if ($responseVersion < 1) {
            throw new WireException(ErrorCode::Invalid);
        }
        $pending = $this->change($schoolId, $sessionId, $contextRevision, function (AiSession $session, array &$state) use (
            $utteranceId, $bindingKey, $responseRef, $responseVersion, $responseHash, $mediaItemId, $durationMs,
            $textLengthCodepoints, $plannedText, $authRevision, $contextRevision,
        ): VoiceContinuityReceipt|array {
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
            if (isset($state['pending_speak']) && $state['pending_speak'] !== $key) {
                throw new WireException(ErrorCode::Conflict);
            }
            if ($binding !== null && ($binding['response_version'] !== 0 || $binding['utterance_id'] !== $utteranceId
                || isset($binding['closed_reason']))) {
                if ($binding['digest'] !== $digest || isset($binding['closed_reason'])) {
                    throw new WireException(ErrorCode::Conflict);
                }

                if ($binding['epoch'] === 0) {
                    return [$binding, $state['provider_session'], $state['epoch'], $state['media_epoch']];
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

            if ($this->voice instanceof LoqumVoiceSessionDriver) {
                $state['pending_speak'] = $key;

                return [$binding, $state['provider_session'], $state['epoch'], $state['media_epoch']];
            }

            return $this->mediaReceipt($session, $binding, 'media_bound');
        });
        if ($pending instanceof VoiceContinuityReceipt) {
            return $pending;
        }
        if (! $this->voice instanceof LoqumVoiceSessionDriver) {
            throw new WireException(ErrorCode::Conflict);
        }

        // Persist the idempotency keys before network I/O. A retry resumes this same generation.
        [$binding, $provider, $epoch, $mediaEpoch] = $pending;
        $reply = $this->voice->speak($provider, $sessionId, $epoch, [
            'binding_key' => $bindingKey, 'speak_key' => $mediaItemId, 'host_generation_ref' => $binding['host_generation_ref'],
            'media_epoch' => $mediaEpoch, 'response_ref' => $responseRef, 'response_version' => $responseVersion,
            'response_hash' => $responseHash, 'display_text' => $plannedText, 'spoken_text' => $plannedText,
        ]);

        return $this->change($schoolId, $sessionId, $contextRevision, function (AiSession $session, array &$state) use (
            $bindingKey, $reply, $authRevision, $contextRevision,
        ): VoiceContinuityReceipt {
            $this->active($session, $state);
            $key = hash('sha256', $bindingKey);
            $binding = $state['bindings'][$key];
            $this->current($binding, $authRevision, $contextRevision);
            if ($binding['host_generation_ref'] !== $reply['host_generation_ref']) {
                throw new WireException(ErrorCode::Conflict);
            }
            if ($binding['epoch'] === $reply['generation_epoch']) {
                return $this->mediaReceipt($session, $binding, 'media_bound', replayed: true);
            }
            $this->confirmGeneration($state, $key, $reply);

            return $this->mediaReceipt($session, $state['bindings'][$key], 'media_bound');
        });
    }

    private function confirmGeneration(array &$state, string $key, array $reply): void
    {
        if (($state['pending_speak'] ?? null) !== $key || $reply['generation_epoch'] !== $state['epoch'] + 1) {
            throw new WireException(ErrorCode::StaleRevision);
        }
        unset($state['pending_speak']);
        $state['media_epoch'] = $reply['media_epoch'];
        $state['epoch'] = $state['bindings'][$key]['epoch'] = $reply['generation_epoch'];
    }

    public function recordPlayoutPortionOrInterrupt(
        string $schoolId, string $sessionId, string $bindingKey, string $receiptKey, string $kind, array $portions,
        ?int $interruptedAtMs, int $generationEpoch, int $closureRevision, int $revision, int $authRevision,
        int $contextRevision, ?string $utteranceId = null,
    ): VoiceContinuityReceipt {
        [$receipt, $provider, $mediaEpoch] = $this->change($schoolId, $sessionId, $contextRevision, function (AiSession $session, array &$state) use (
            $bindingKey, $receiptKey, $kind, $portions, $interruptedAtMs, $generationEpoch, $closureRevision, $revision,
            $authRevision, $contextRevision, $utteranceId,
        ): array {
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

                return [$this->mediaReceipt($session, $binding, 'receipt_recorded', $portions, $interruptedAtMs, replayed: true),
                    $state['provider_session'], $state['media_epoch'] ?? 1];
            }
            $this->active($session, $state);
            // Browser playout carries a media epoch and closure fence. An explicit auth revision is an additional fence.
            $this->current($binding, $authRevision === 0 ? $binding['auth_revision'] : $authRevision, $contextRevision);
            if ($binding['epoch'] === 0 || $binding['epoch'] !== $generationEpoch || $binding['closure_revision'] !== $closureRevision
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

            return [$this->mediaReceipt($session, $binding, 'receipt_recorded', $portions, $interruptedAtMs),
                $state['provider_session'], $state['media_epoch'] ?? 1];
        });
        if ($kind === 'interrupted' && ! $receipt->replayed && $this->voice instanceof LoqumVoiceSessionDriver) {
            $this->voice->interrupt($provider, $generationEpoch, $mediaEpoch, $kind, $interruptedAtMs);
        }

        return $receipt;
    }

    public function revokeOrCloseVoiceContinuity(
        string $schoolId, string $sessionId, string $targetKey, string $reason, int $expectedRevision,
        int $authRevision, int $contextRevision,
    ): VoicePlayoutRevokeDecision {
        $reason = $this->closureReason($reason);
        [$decision, $handle, $epoch, $mediaEpoch] = $this->change($schoolId, $sessionId, $contextRevision, function (AiSession $session, array &$state) use (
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
            $wholeSession = in_array($reason, ['consent_withdrawn', 'session_closed', 'reaped'], true)
                || ($targetKey === $session->id && in_array($reason, ['terminal_unknown', 'media_reset', 'stream_timeout'], true));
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
            $pending = $state['pending_speak'] ?? null;
            if ($pending !== null && isset($state['bindings'][$pending]['closed_reason'])) {
                unset($state['pending_speak']);
            }
            $handle = null;
            if ($wholeSession) {
                $state['session'] ??= $this->closeRecord(['closure_revision' => 0], $reason);
                if (isset($state['provider_session'])) {
                    $handle = $this->handle($session, $state);
                }
            }

            return [new VoicePlayoutRevokeDecision(true, $session->id, $targetKey, $reason, $record['closure_revision'],
                suppressedTail: true, textFallbackRetained: true, preservedActionEffects: true, replayed: $replayed),
                $handle, $state['epoch'], $state['media_epoch'] ?? 1];
        });
        if ($handle !== null && $this->voice instanceof LoqumVoiceSessionDriver) {
            $this->voice->closeSession($handle, $reason, $epoch, $mediaEpoch);
        } elseif ($handle !== null) {
            $this->voice->close($handle);
        }

        return $decision;
    }

    private function handle(AiSession $session, array $state): VoiceSessionHandle
    {
        $request = new VoiceSessionRequest($session->id, $session->student_id, $session->kb_topic_id, $session->cnt_module_id);

        return new VoiceSessionHandle($state['provider_session'], $request->hostContext());
    }

    private function closureReason(string $reason): string
    {
        return match ($reason) {
            'source_revoked', 'response_superseded', 'session_closed', 'consent_withdrawn',
            'media_reset', 'stream_timeout', 'reaped', 'superseded' => $reason,
            default => 'terminal_unknown',
        };
    }

    private function change(string $schoolId, string $sessionId, int $contextRevision, Closure $work): mixed
    {
        return DB::transaction(function () use ($schoolId, $sessionId, $contextRevision, $work): mixed {
            $query = AiSession::query()->where('ai_sessions.school_id', $schoolId)->whereKey($sessionId);
            $query->lockForUpdate();
            $session = $query->first() ?? throw new WireException(ErrorCode::NotFound);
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
        $reserved = $media['response_version'] === 0;
        $remote = $this->voice instanceof LoqumVoiceSessionDriver;

        return $state['bindings'][hash('sha256', $bindingKey)] = [
            'key' => $bindingKey, 'utterance_id' => $utterance['id'], 'turn_id' => $utterance['turn_id'],
            'epoch' => $reserved || $remote ? 0 : ++$state['epoch'],
            'host_generation_ref' => $reserved ? null : (string) Str::uuid7(),
            'auth_revision' => $utterance['auth_revision'],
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

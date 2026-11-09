<?php

declare(strict_types=1);

namespace App\Workspace;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

/**
 * Fixed owner HTTP relay for Student text journey turns, history, and runtime continuation (I32, I33).
 * Never fabricates assistant replies, usage, or profile state in the BFF.
 */
final class HttpStudentTextJourneyRelay implements StudentTextJourneyRelayPort
{
    public function submitTurn(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array {
        $reply = $this->send($proof, 'student.journey.turns.submit', [
            'session_id' => $sessionId,
            'school_id' => $payload['school_id'],
            'selection_revision' => $payload['selection_revision'],
            'turn_sequence' => $payload['turn_sequence'],
            'message_text' => $payload['message_text'],
            'expected_context_revision' => $payload['expected_context_revision'],
            'body_digest' => $bodyDigest,
        ], $operationId);

        return $this->translateTurnReply($reply);
    }

    public function readTurnHistory(
        StudentActorProof $proof,
        string $sessionId,
        ?int $afterTurn = null,
        ?string $selectionRevision = null,
    ): array {
        $reply = $this->send($proof, 'student.journey.turns.history', array_filter([
            'session_id' => $sessionId,
            'after_turn' => $afterTurn,
            'selection_revision' => $selectionRevision,
        ], static fn (mixed $v): bool => $v !== null));

        return $this->translateHistoryReply($reply);
    }

    public function readTurnStatus(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
    ): array {
        $reply = $this->send($proof, 'student.journey.turns.status', [
            'session_id' => $sessionId,
            'target_operation_id' => $operationId,
        ], $operationId);

        return $this->translateTurnReply($reply);
    }

    public function continueRuntimeSession(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        string $selectionRevision,
        int $expectedTurnSequence,
    ): array {
        $reply = $this->send($proof, 'student.journey.runtime.continue', [
            'session_id' => $sessionId,
            'selection_revision' => $selectionRevision,
            'expected_turn_sequence' => $expectedTurnSequence,
        ], $operationId);

        return $this->translateContinuationReply($reply);
    }

    private function send(
        #[SensitiveParameter] StudentActorProof $proof,
        string $purpose,
        array $payload,
        ?string $operationId = null,
    ): ?Response {
        $url = config('student.ai_url');
        $parts = is_string($url) ? parse_url($url) : false;
        $testHttp = app()->environment('testing') && ($parts['scheme'] ?? null) === 'http'
            && ($parts['host'] ?? null) === '127.0.0.1';
        if (! is_array($parts) || (! $testHttp && ($parts['scheme'] ?? null) !== 'https')
            || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }
        $secret = config('student.ai_service_credential');
        if (! is_string($secret) || $secret === '' || preg_match('/[\r\n]/', $secret)) {
            return null;
        }
        if ($proof->audience !== 'ai' || $proof->credential === '' || preg_match('/[\r\n]/', $proof->credential)) {
            return null;
        }

        $envelope = [
            'operation_id' => $operationId ?? (string) Str::uuid(),
            'correlation_id' => (string) Str::uuid(),
            'causation_id' => null,
            'actor_credential' => $proof->credential,
            'reason' => null,
            'scope' => [
                'type' => isset($payload['school_id']) && is_string($payload['school_id']) ? 'school' : 'platform',
                'owner' => 'ai',
                'id' => is_string($payload['school_id'] ?? null) ? $payload['school_id'] : null,
                'purpose' => $purpose,
            ],
            'payload' => $payload,
        ];

        try {
            return Http::withHeaders([
                'Accept' => 'application/json',
                'Authorization' => 'Bearer '.$secret,
            ])->withOptions([
                'allow_redirects' => false,
                'cookies' => false,
            ])->connectTimeout(1)->timeout(3)->post(rtrim($url, '/').'/internal/v1/student/workspace', $envelope);
        } catch (Throwable) {
            return null;
        }
    }

    private function translateTurnReply(?Response $reply): array
    {
        if ($reply?->status() === 202 && $reply->json('status') === 'pending') {
            $result = $reply->json('data.result');
            if (is_array($result) && is_string($result['session_id'] ?? null) && Str::isUuid($result['session_id'])
                && is_string($result['operation_id'] ?? null) && Str::isUuid($result['operation_id'])
                && is_int($result['turn_sequence'] ?? null)) {
                return [
                    'status' => 202,
                    'body' => [
                        'state' => 'turn_pending',
                        'session_id' => $result['session_id'],
                        'operation_id' => $result['operation_id'],
                        'turn_sequence' => $result['turn_sequence'],
                        'reply_text' => null,
                    ],
                ];
            }

            return $this->unavailable();
        }

        $error = $this->checkErrorOrUnavailable($reply);
        if ($error !== null) {
            return $error;
        }
        $result = $reply?->json('data.result');
        if (! is_array($result) || ! is_string($result['session_id'] ?? null) || ! Str::isUuid($result['session_id'])
            || ! is_int($result['turn_sequence'] ?? null) || $result['turn_sequence'] < 1
            || ! is_string($result['reply_text'] ?? null) || $result['reply_text'] === '') {
            return $this->unavailable();
        }

        return [
            'status' => 200,
            'body' => [
                'state' => 'turn_completed',
                'session_id' => $result['session_id'],
                'operation_id' => is_string($result['operation_id'] ?? null) ? $result['operation_id'] : null,
                'turn_sequence' => $result['turn_sequence'],
                'message_ref' => is_string($result['message_ref'] ?? null) ? $result['message_ref'] : null,
                'reply_message_ref' => is_string($result['reply_message_ref'] ?? null) ? $result['reply_message_ref'] : null,
                'reply_text' => $result['reply_text'],
                'deployment_id' => is_string($result['deployment_id'] ?? null) ? $result['deployment_id'] : null,
                'replayed' => (bool) ($result['replayed'] ?? false),
            ],
        ];
    }

    private function translateHistoryReply(?Response $reply): array
    {
        $error = $this->checkErrorOrUnavailable($reply);
        if ($error !== null) {
            return $error;
        }
        $result = $reply?->json('data.result');
        if (! is_array($result) || ! is_string($result['session_id'] ?? null) || ! Str::isUuid($result['session_id'])
            || ! is_array($result['turns'] ?? null)) {
            return $this->unavailable();
        }

        return [
            'status' => 200,
            'body' => [
                'state' => 'ready',
                'session_id' => $result['session_id'],
                'selection_revision' => is_string($result['selection_revision'] ?? null) ? $result['selection_revision'] : null,
                'turn_count' => count($result['turns']),
                'turns' => array_values($result['turns']),
                'ai_availability' => is_string($result['ai_availability'] ?? null) ? $result['ai_availability'] : 'available',
            ],
        ];
    }

    private function translateContinuationReply(?Response $reply): array
    {
        $error = $this->checkErrorOrUnavailable($reply);
        if ($error !== null) {
            return $error;
        }
        $result = $reply?->json('data.result');
        if (! is_array($result) || ! is_string($result['session_id'] ?? null) || ! Str::isUuid($result['session_id'])
            || ! is_int($result['resumed_at_turn'] ?? null)) {
            return $this->unavailable();
        }

        return [
            'status' => 200,
            'body' => [
                'state' => 'runtime_continued',
                'session_id' => $result['session_id'],
                'predecessor_session_id' => is_string($result['predecessor_session_id'] ?? null) ? $result['predecessor_session_id'] : null,
                'operation_id' => is_string($result['operation_id'] ?? null) ? $result['operation_id'] : null,
                'resumed_at_turn' => $result['resumed_at_turn'],
                'selection_revision' => is_string($result['selection_revision'] ?? null) ? $result['selection_revision'] : null,
                'profile_digest' => is_string($result['profile_digest'] ?? null) ? $result['profile_digest'] : null,
                'material_digest' => is_string($result['material_digest'] ?? null) ? $result['material_digest'] : null,
                'writable' => (bool) ($result['writable'] ?? true),
            ],
        ];
    }

    private function checkErrorOrUnavailable(?Response $reply): ?array
    {
        if ($reply === null) {
            return $this->unavailable();
        }
        $httpStatus = $reply->status();
        if ($httpStatus === 401) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }
        if ($httpStatus === 403) {
            $code = $reply->json('error.code') ?? $reply->json('reason');
            if ($code === 'consent_revoked' || $reply->json('state') === 'consent_revoked') {
                return [
                    'status' => 403,
                    'body' => [
                        'state' => 'consent_revoked',
                        'reason' => 'personal_data_consent_required',
                    ],
                ];
            }

            return [
                'status' => 403,
                'body' => [
                    'state' => 'denied',
                    'reason' => is_string($code) && $code !== '' ? $code : 'access_denied',
                ],
            ];
        }
        if ($httpStatus === 409) {
            return [
                'status' => 409,
                'body' => [
                    'state' => is_string($reply->json('state')) ? $reply->json('state') : 'conflict',
                    'reason' => is_string($reply->json('reason')) ? $reply->json('reason') : 'turn_sequence_conflict',
                ],
            ];
        }
        if ($httpStatus !== 200 || $reply->json('status') !== 'done'
            || $reply->json('outcome') !== null || $reply->json('error') !== null) {
            return $this->unavailable();
        }

        return null;
    }

    private function unavailable(): array
    {
        return [
            'status' => 503,
            'body' => [
                'state' => 'unavailable',
                'reason' => 'admitted_text_journey_deployment_unavailable',
            ],
        ];
    }
}

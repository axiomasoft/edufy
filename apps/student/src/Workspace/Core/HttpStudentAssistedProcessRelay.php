<?php

declare(strict_types=1);

namespace App\Workspace;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

/**
 * Fixed owner HTTP relay for Student BFF package-assisted parent/school process views and confirmed actions (P10 / I34, I45).
 * Never fabricates owner facts, permissions, or official grades in the BFF.
 */
final class HttpStudentAssistedProcessRelay implements StudentAssistedProcessRelayPort
{
    public function readAssistedProcessView(
        StudentActorProof $proof,
        string $processId,
        string $schoolId,
        string $processKind,
        string $audience,
        ?string $studentId = null,
        ?string $factRevision = null,
    ): array {
        $reply = $this->send($proof, 'student.assisted_process.view', array_filter([
            'process_id' => $processId,
            'school_id' => $schoolId,
            'process_kind' => $processKind,
            'audience' => $audience,
            'student_id' => $studentId,
            'fact_revision' => $factRevision,
        ], static fn (mixed $v): bool => $v !== null));

        return $this->translateViewReply($reply);
    }

    public function confirmAssistedProcessAction(
        StudentActorProof $proof,
        string $processId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array {
        $reply = $this->send($proof, 'student.assisted_process.confirm', [
            'process_id' => $processId,
            'school_id' => $payload['school_id'],
            'process_kind' => $payload['process_kind'],
            'audience' => $payload['audience'],
            'student_id' => $payload['student_id'] ?? null,
            'action_id' => $payload['action_id'],
            'fact_revision' => $payload['fact_revision'],
            'proposal_digest' => $payload['proposal_digest'],
            'action_payload' => $payload['action_payload'] ?? [],
            'body_digest' => $bodyDigest,
        ], $operationId);

        return $this->translateActionReply($reply);
    }

    public function reconcileAssistedProcessAction(
        StudentActorProof $proof,
        string $processId,
        string $operationId,
    ): array {
        $reply = $this->send($proof, 'student.assisted_process.reconcile', [
            'process_id' => $processId,
            'target_operation_id' => $operationId,
        ], $operationId);

        return $this->translateActionReply($reply);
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

    private function translateViewReply(?Response $reply): array
    {
        $error = $this->checkErrorOrUnavailable($reply);
        if ($error !== null) {
            return $error;
        }
        $result = $reply?->json('data.result');
        if (! is_array($result) || ! is_string($result['process_id'] ?? null) || ! Str::isUuid($result['process_id'])
            || ! is_string($result['fact_revision'] ?? null) || $result['fact_revision'] === '') {
            return $this->unavailable();
        }

        return [
            'status' => 200,
            'body' => [
                'state' => 'ready',
                'process_id' => $result['process_id'],
                'process_kind' => is_string($result['process_kind'] ?? null) ? $result['process_kind'] : 'unknown',
                'audience' => is_string($result['audience'] ?? null) ? $result['audience'] : 'parent',
                'fact_revision' => $result['fact_revision'],
                'confirmable' => (bool) ($result['confirmable'] ?? false),
                'data_minimized' => (bool) ($result['data_minimized'] ?? true),
                'explanation_text' => is_string($result['explanation_text'] ?? null) ? $result['explanation_text'] : null,
                'proposal' => is_array($result['proposal'] ?? null) ? $result['proposal'] : [],
            ],
        ];
    }

    private function translateActionReply(?Response $reply): array
    {
        $error = $this->checkErrorOrUnavailable($reply);
        if ($error !== null) {
            return $error;
        }
        $result = $reply?->json('data.result');
        if (! is_array($result) || ! is_string($result['process_id'] ?? null) || ! Str::isUuid($result['process_id'])
            || ! is_string($result['action_id'] ?? null) || $result['action_id'] === '') {
            return $this->unavailable();
        }

        return [
            'status' => 200,
            'body' => [
                'state' => 'action_confirmed',
                'process_id' => $result['process_id'],
                'operation_id' => is_string($result['operation_id'] ?? null) ? $result['operation_id'] : null,
                'action_id' => $result['action_id'],
                'fact_revision' => is_string($result['fact_revision'] ?? null) ? $result['fact_revision'] : null,
                'owner_effect_ref' => is_string($result['owner_effect_ref'] ?? null) ? $result['owner_effect_ref'] : null,
                'official_grade_inferred' => false,
                'replayed' => (bool) ($result['replayed'] ?? false),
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
                    'reason' => is_string($reply->json('reason')) ? $reply->json('reason') : 'process_action_conflict',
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
                'reason' => 'assisted_process_protocol_unavailable',
            ],
        ];
    }
}

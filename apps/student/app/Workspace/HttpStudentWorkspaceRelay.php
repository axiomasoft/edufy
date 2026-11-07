<?php

declare(strict_types=1);

namespace App\Workspace;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

/**
 * Fixed owner relay for Student workspace operations (ADR-007, I26 S2/S10/C4/C7).
 * Sends only machine bearer and actor_credential in envelope; never forwards browser cookies,
 * CSRF headers, or unvalidated parameters. Enforces 4096-byte UTF-8 passage guard and fail-closed responses.
 */
final class HttpStudentWorkspaceRelay implements StudentWorkspaceRelayPort
{
    public const MAX_PASSAGE_BYTES = 4096;

    public function readContext(StudentActorProof $proof, array $selectors): array
    {
        $reply = $this->send($proof, 'student.workspace.context.read', array_filter([
            'school_id' => $selectors['school_id'] ?? null,
            'topic_id' => $selectors['topic_id'] ?? null,
            'module_id' => $selectors['module_id'] ?? null,
        ], static fn (mixed $v): bool => $v !== null));

        return $this->translateContextReply($reply);
    }

    public function discoverSessions(StudentActorProof $proof, array $query): array
    {
        $reply = $this->send($proof, 'student.workspace.sessions.discover', array_filter([
            'school_id' => $query['school_id'] ?? null,
            'topic_id' => $query['topic_id'] ?? null,
            'cursor' => $query['cursor'] ?? null,
            'selection_revision' => $query['selection_revision'] ?? null,
        ], static fn (mixed $v): bool => $v !== null));

        return $this->translateDiscoveryReply($reply);
    }

    public function startSession(StudentActorProof $proof, string $operationId, array $payload, string $bodyDigest): array
    {
        /** @var LearningContextPayload $context */
        $context = $payload['context'];
        $reply = $this->send($proof, 'student.workspace.sessions.start', [
            'school_id' => $payload['school_id'],
            'topic_id' => $payload['topic_id'],
            'module_id' => $payload['module_id'],
            'selection_revision' => $payload['selection_revision'],
            'body_digest' => $bodyDigest,
            'learning_context' => $context->toArray(),
        ], $operationId);

        return $this->translateSessionReply($reply, allowStartPending: true);
    }

    public function readSession(StudentActorProof $proof, string $sessionId, ?string $selectionRevision): array
    {
        $reply = $this->send($proof, 'student.workspace.sessions.read', array_filter([
            'session_id' => $sessionId,
            'selection_revision' => $selectionRevision,
        ], static fn (mixed $v): bool => $v !== null));

        return $this->translateSessionReply($reply, allowStartPending: true);
    }

    public function updateContext(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        int $expectedRevision,
        string $selectionRevision,
        LearningContextPayload $context,
        string $bodyDigest,
    ): array {
        $reply = $this->send($proof, 'student.workspace.sessions.update_context', [
            'session_id' => $sessionId,
            'expected_revision' => $expectedRevision,
            'selection_revision' => $selectionRevision,
            'body_digest' => $bodyDigest,
            'learning_context' => $context->toArray(),
        ], $operationId);

        return $this->translateUpdateReply($reply);
    }

    public function reconcile(StudentActorProof $proof, ?string $sessionId, ?string $operationId): array
    {
        $reply = $this->send($proof, 'student.workspace.sessions.reconcile', array_filter([
            'session_id' => $sessionId,
            'target_operation_id' => $operationId,
        ], static fn (mixed $v): bool => $v !== null), $operationId);

        if ($reply === null) {
            return [
                'status' => 503,
                'body' => ['state' => 'unavailable', 'reconcile_status' => 'unknown'],
            ];
        }

        $translated = $this->translateSessionReply($reply, allowStartPending: true);
        if (($translated['body']['state'] ?? null) === 'unavailable') {
            $translated['body']['reconcile_status'] = 'unknown';
        }

        return $translated;
    }

    public function continueTerminalSession(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        string $selectionRevision,
    ): array {
        $reply = $this->send($proof, 'student.workspace.sessions.continue_terminal', [
            'predecessor_session_id' => $sessionId,
            'selection_revision' => $selectionRevision,
        ], $operationId);

        return $this->translateSessionReply($reply, allowStartPending: true);
    }

    public function requestHandoff(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        string $selectionRevision,
        string $problemSummary,
        string $bodyDigest,
    ): array {
        $reply = $this->send($proof, 'student.workspace.sessions.handoff.request', [
            'session_id' => $sessionId,
            'selection_revision' => $selectionRevision,
            'problem_summary' => $problemSummary,
            'body_digest' => $bodyDigest,
        ], $operationId);

        return $this->translateHandoffReply($reply);
    }

    public function readHandoffStatus(StudentActorProof $proof, string $sessionId, string $operationId): array
    {
        $reply = $this->send($proof, 'student.workspace.sessions.handoff.status', [
            'session_id' => $sessionId,
            'target_operation_id' => $operationId,
        ], $operationId);

        return $this->translateHandoffReply($reply);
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

    private function translateContextReply(?Response $reply): array
    {
        $error = $this->checkErrorOrUnavailable($reply);
        if ($error !== null) {
            return $error;
        }
        $result = $reply?->json('data.result');
        if (! is_array($result) || ! is_string($result['selection_revision'] ?? null) || $result['selection_revision'] === '') {
            return $this->unavailable();
        }
        $state = $result['state'] ?? 'ready';
        if (! in_array($state, ['ready', 'authorized_empty'], true)) {
            return $this->unavailable();
        }
        $choices = $result['choices'] ?? [];
        if (! is_array($choices)) {
            return $this->unavailable();
        }
        $sanitizedChoices = [];
        foreach ($choices as $choice) {
            if (! is_array($choice) || ! is_string($choice['school_id'] ?? null) || ! Str::isUuid($choice['school_id'])
                || ! is_string($choice['topic_id'] ?? null) || $choice['topic_id'] === ''
                || ! is_string($choice['school_label'] ?? null) || ! is_string($choice['topic_label'] ?? null)) {
                return $this->unavailable();
            }
            $sanitizedChoices[] = [
                'school_id' => $choice['school_id'],
                'school_label' => $choice['school_label'],
                'topic_id' => $choice['topic_id'],
                'topic_label' => $choice['topic_label'],
                'discipline_label' => is_string($choice['discipline_label'] ?? null) ? $choice['discipline_label'] : null,
                'module_id' => is_string($choice['module_id'] ?? null) ? $choice['module_id'] : null,
            ];
        }

        $body = [
            'state' => $sanitizedChoices === [] ? 'authorized_empty' : $state,
            'selection_revision' => $result['selection_revision'],
            'school_id' => is_string($result['school_id'] ?? null) ? $result['school_id'] : null,
            'learner_id' => is_string($result['learner_id'] ?? null) && Str::isUuid($result['learner_id']) ? $result['learner_id'] : null,
            'empty_timetable' => (bool) ($result['empty_timetable'] ?? false),
            'choices' => $sanitizedChoices,
        ];

        if (isset($result['material']) && is_array($result['material'])) {
            $material = self::sanitizeMaterial($result['material']);
            if ($material === null) {
                return $this->unavailable();
            }
            $body['material'] = $material;
        }

        return ['status' => 200, 'body' => $body];
    }

    private function translateDiscoveryReply(?Response $reply): array
    {
        $error = $this->checkErrorOrUnavailable($reply);
        if ($error !== null) {
            return $error;
        }
        $result = $reply?->json('data.result');
        if (! is_array($result) || ! is_string($result['selection_revision'] ?? null) || ! is_array($result['sessions'] ?? null)) {
            return $this->unavailable();
        }
        $sessions = [];
        foreach ($result['sessions'] as $row) {
            if (! is_array($row) || ! is_string($row['session_id'] ?? null) || ! Str::isUuid($row['session_id'])
                || ! is_string($row['school_id'] ?? null) || ! Str::isUuid($row['school_id'])
                || ! is_string($row['topic_id'] ?? null) || ! is_int($row['learning_context_revision'] ?? null)) {
                return $this->unavailable();
            }
            $sessions[] = [
                'session_id' => $row['session_id'],
                'school_id' => $row['school_id'],
                'topic_id' => $row['topic_id'],
                'topic_label' => is_string($row['topic_label'] ?? null) ? $row['topic_label'] : $row['topic_id'],
                'educational_status' => is_string($row['educational_status'] ?? null) ? $row['educational_status'] : 'active',
                'initialization_status' => is_string($row['initialization_status'] ?? null) ? $row['initialization_status'] : 'ready',
                'closure_status' => is_string($row['closure_status'] ?? null) ? $row['closure_status'] : 'none',
                'learning_context_revision' => $row['learning_context_revision'],
                'has_learning_context' => (bool) ($row['has_learning_context'] ?? false),
            ];
        }

        return [
            'status' => 200,
            'body' => [
                'state' => $sessions === [] ? 'authorized_empty' : 'ready',
                'selection_revision' => $result['selection_revision'],
                'sessions' => $sessions,
                'next_cursor' => is_string($result['next_cursor'] ?? null) ? $result['next_cursor'] : null,
                'history_complete' => false,
            ],
        ];
    }

    private function translateSessionReply(?Response $reply, bool $allowStartPending = false): array
    {
        if ($allowStartPending && $reply?->status() === 202 && $reply->json('status') === 'pending') {
            $result = $reply->json('data.result');
            if (is_array($result) && is_string($result['session_id'] ?? null) && Str::isUuid($result['session_id'])
                && is_string($result['operation_id'] ?? null) && Str::isUuid($result['operation_id'])
                && ($result['initialization_status'] ?? null) === 'pending_context') {
                return [
                    'status' => 202,
                    'body' => [
                        'state' => 'start_pending',
                        'operation_id' => $result['operation_id'],
                        'session_id' => $result['session_id'],
                        'school_id' => is_string($result['school_id'] ?? null) ? $result['school_id'] : null,
                        'topic_id' => is_string($result['topic_id'] ?? null) ? $result['topic_id'] : null,
                        'selection_revision' => is_string($result['selection_revision'] ?? null) ? $result['selection_revision'] : null,
                        'initialization_status' => 'pending_context',
                        'educational_status' => 'active',
                        'closure_status' => 'none',
                        'learning_context' => null,
                        'learning_context_revision' => 0,
                        'writable' => true,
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
            || ! is_int($result['learning_context_revision'] ?? null) || $result['learning_context_revision'] < 0) {
            return $this->unavailable();
        }

        return [
            'status' => 200,
            'body' => self::sanitizeSessionBody($result),
        ];
    }

    private function translateUpdateReply(?Response $reply): array
    {
        $error = $this->checkErrorOrUnavailable($reply);
        if ($error !== null) {
            return $error;
        }
        $result = $reply?->json('data.result');
        if (! is_array($result) || ! is_string($result['session_id'] ?? null) || ! Str::isUuid($result['session_id'])
            || ! is_int($result['learning_context_revision'] ?? null) || $result['learning_context_revision'] < 1
            || ! is_array($result['learning_context'] ?? null)) {
            return $this->unavailable();
        }

        return [
            'status' => 200,
            'body' => [
                'state' => 'saved',
                'session_id' => $result['session_id'],
                'operation_id' => is_string($result['operation_id'] ?? null) ? $result['operation_id'] : null,
                'selection_revision' => is_string($result['selection_revision'] ?? null) ? $result['selection_revision'] : null,
                'learning_context_revision' => $result['learning_context_revision'],
                'learning_context' => $result['learning_context'],
                'noop' => (bool) ($result['noop'] ?? false),
                'writable' => true,
            ],
        ];
    }

    private function translateHandoffReply(?Response $reply): array
    {
        $error = $this->checkErrorOrUnavailable($reply);
        if ($error !== null) {
            return $error;
        }
        $result = $reply?->json('data.result');
        $handoffStatus = is_array($result) ? ($result['handoff_status'] ?? null) : null;
        if (! is_array($result) || ! is_string($result['session_id'] ?? null) || ! Str::isUuid($result['session_id'])
            || ! is_string($result['operation_id'] ?? null) || ! Str::isUuid($result['operation_id'])
            || ! in_array($handoffStatus, ['requested', 'receiver_persisted', 'human_acknowledged'], true)) {
            return $this->unavailable();
        }

        return [
            'status' => 200,
            'body' => [
                'state' => 'handoff_'.$handoffStatus,
                'handoff_status' => $handoffStatus,
                'session_id' => $result['session_id'],
                'operation_id' => $result['operation_id'],
                'teacher_informed' => $handoffStatus === 'human_acknowledged',
            ],
        ];
    }

    public static function sanitizeSessionBody(array $result): array
    {
        $educationalStatus = is_string($result['educational_status'] ?? null) ? $result['educational_status'] : 'active';
        $closureStatus = is_string($result['closure_status'] ?? null) ? $result['closure_status'] : 'none';
        $initStatus = is_string($result['initialization_status'] ?? null) ? $result['initialization_status'] : 'ready';
        $closed = $educationalStatus !== 'active' || $closureStatus !== 'none';
        $revision = (int) ($result['learning_context_revision'] ?? 0);
        $context = is_array($result['learning_context'] ?? null) ? [
            'version' => 1,
            'goal' => (string) ($result['learning_context']['goal'] ?? ''),
            'mode' => (string) ($result['learning_context']['mode'] ?? 'explain'),
            'checkpoint' => isset($result['learning_context']['checkpoint']) ? (string) $result['learning_context']['checkpoint'] : null,
            'next_step' => isset($result['learning_context']['next_step']) ? (string) $result['learning_context']['next_step'] : null,
        ] : null;
        $erased = (bool) ($result['erased'] ?? ($context === null && $revision > 0 && $initStatus === 'ready'));
        $state = $closed ? 'session_closed' : ($initStatus === 'pending_context' ? 'start_pending' : 'ready');

        $finalizedOutput = null;
        if ($closureStatus === 'finalized'
            && ($result['disclosure_authorized'] ?? false) === true
            && ($result['capture_confirmed'] ?? false) === true
            && is_array($result['finalized_output'] ?? null)) {
            $finalizedOutput = [
                'summary' => is_string($result['finalized_output']['summary'] ?? null) ? $result['finalized_output']['summary'] : null,
                'published_at' => is_string($result['finalized_output']['published_at'] ?? null) ? $result['finalized_output']['published_at'] : null,
            ];
        }

        return [
            'state' => $state,
            'session_id' => $result['session_id'],
            'predecessor_session_id' => is_string($result['predecessor_session_id'] ?? null) ? $result['predecessor_session_id'] : null,
            'operation_id' => is_string($result['operation_id'] ?? null) ? $result['operation_id'] : null,
            'school_id' => is_string($result['school_id'] ?? null) ? $result['school_id'] : null,
            'topic_id' => is_string($result['topic_id'] ?? null) ? $result['topic_id'] : null,
            'module_id' => is_string($result['module_id'] ?? null) ? $result['module_id'] : null,
            'selection_revision' => is_string($result['selection_revision'] ?? null) ? $result['selection_revision'] : null,
            'educational_status' => $educationalStatus,
            'initialization_status' => $initStatus,
            'closure_status' => $closureStatus,
            'learning_context' => $context,
            'learning_context_revision' => $revision,
            'erased' => $erased,
            'writable' => ! $closed,
            'conversation_ref' => is_string($result['conversation_ref'] ?? null) ? $result['conversation_ref'] : null,
            'runtime_ref' => is_string($result['runtime_ref'] ?? null) ? $result['runtime_ref'] : null,
            'ai_availability' => in_array($result['ai_availability'] ?? 'available', ['available', 'disabled', 'entitlement_denied', 'provider_unavailable'], true)
                ? $result['ai_availability'] : 'available',
            'finalized_output' => $finalizedOutput,
        ];
    }

    public static function sanitizeMaterial(array $material): ?array
    {
        $allowedStatuses = ['available', 'missing', 'unpublished', 'withdrawn', 'stale', 'denied', 'empty'];
        $status = $material['status'] ?? null;
        if (! is_string($status) || ! in_array($status, $allowedStatuses, true)) {
            return null;
        }

        $audience = $material['audience'] ?? 'student';
        $passage = $material['passage'] ?? null;
        $expectedHash = $material['section_hash'] ?? null;

        if ($status === 'available') {
            if ($audience !== 'student' || ! is_string($passage) || ! mb_check_encoding($passage, 'UTF-8')
                || strlen($passage) > self::MAX_PASSAGE_BYTES) {
                return [
                    'status' => 'denied',
                    'reason' => 'material_passage_policy_refused',
                    'entry_id' => is_string($material['entry_id'] ?? null) ? $material['entry_id'] : null,
                    'material_revision' => is_int($material['material_revision'] ?? null) ? $material['material_revision'] : null,
                    'publication_basis' => null,
                    'section_hash' => null,
                    'observed_at' => is_string($material['observed_at'] ?? null) ? $material['observed_at'] : null,
                    'passage' => null,
                ];
            }
            if (is_string($expectedHash) && $expectedHash !== '' && ! hash_equals($expectedHash, hash('sha256', $passage))) {
                return [
                    'status' => 'stale',
                    'reason' => 'material_section_hash_mismatch',
                    'entry_id' => is_string($material['entry_id'] ?? null) ? $material['entry_id'] : null,
                    'material_revision' => is_int($material['material_revision'] ?? null) ? $material['material_revision'] : null,
                    'publication_basis' => null,
                    'section_hash' => null,
                    'observed_at' => is_string($material['observed_at'] ?? null) ? $material['observed_at'] : null,
                    'passage' => null,
                ];
            }
        } else {
            $passage = null;
        }

        return [
            'status' => $status,
            'entry_id' => is_string($material['entry_id'] ?? null) ? $material['entry_id'] : null,
            'material_revision' => is_int($material['material_revision'] ?? null) ? $material['material_revision'] : null,
            'publication_basis' => is_string($material['publication_basis'] ?? null) ? $material['publication_basis'] : null,
            'section_hash' => is_string($expectedHash) ? $expectedHash : null,
            'observed_at' => is_string($material['observed_at'] ?? null) ? $material['observed_at'] : null,
            'byte_length' => is_string($passage) ? strlen($passage) : 0,
            'passage' => $passage,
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
            $state = $reply->json('state');
            $allowedConflictStates = ['stale_checkpoint', 'session_closed', 'conflict'];

            return [
                'status' => 409,
                'body' => [
                    'state' => is_string($state) && in_array($state, $allowedConflictStates, true) ? $state : 'conflict',
                    'reason' => is_string($reply->json('reason')) ? $reply->json('reason') : 'conflict',
                    'learning_context_revision' => is_int($reply->json('learning_context_revision')) ? $reply->json('learning_context_revision') : null,
                    'learning_context' => is_array($reply->json('learning_context')) ? $reply->json('learning_context') : null,
                    'erased' => (bool) ($reply->json('erased') ?? false),
                    'writable' => (bool) ($reply->json('writable') ?? false),
                ],
            ];
        }
        if ($httpStatus === 422) {
            return [
                'status' => 422,
                'body' => [
                    'state' => 'invalid_input',
                    'reason' => is_string($reply->json('reason')) ? $reply->json('reason') : 'validation_failed',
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
        return ['status' => 503, 'body' => ['state' => 'unavailable']];
    }
}

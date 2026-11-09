<?php

declare(strict_types=1);

namespace App\Workspace;

use App\Auth\IdentityRelay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Student BFF workspace and session continuation controller (I26).
 * Presentation and opaque credential custody only: no business SQL schema, no fabricated model output,
 * no browser-supplied actor/role/grant authority, and strict <= 2 sequential owner hop budget.
 */
final class WorkspaceController
{
    private const FORBIDDEN_AUTHORITY_KEYS = [
        'actor_id',
        'student_id',
        'learner_id',
        'role',
        'roles',
        'permissions',
        'grants',
        'acting_as',
        'actor_credential',
        'service_credential',
        'policy_approved',
        'mastery',
        'confidence',
        'instructions',
        'teacher_id',
        'recipient_id',
        'parent_link_id',
        'transcript',
        'messages',
    ];

    public function __construct(
        private readonly StudentWorkspaceRelayPort $relay,
        private readonly IdentityRelay $identity,
    ) {}

    public function context(Request $request): JsonResponse
    {
        if ($guard = $this->precheck($request, ['school_id', 'topic_id', 'module_id'], allowBody: false)) {
            return $guard;
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }

        $schoolId = $request->query('school_id');
        $topicId = $request->query('topic_id');
        $moduleId = $request->query('module_id');
        if (($schoolId !== null && (! is_string($schoolId) || ! Str::isUuid($schoolId)))
            || ($topicId !== null && (! is_string($topicId) || $topicId === '' || strlen($topicId) > 128))
            || ($moduleId !== null && (! is_string($moduleId) || ! Str::isUuid($moduleId)))) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_context_selector']);
        }

        $result = $this->relay->readContext($proof, [
            'school_id' => $schoolId,
            'topic_id' => $topicId,
            'module_id' => $moduleId,
        ]);

        return $this->finalizeRelayResult($request, $result);
    }

    public function discover(Request $request): JsonResponse
    {
        if ($guard = $this->precheck($request, ['school_id', 'topic_id', 'cursor', 'selection_revision'], allowBody: false)) {
            return $guard;
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }

        $schoolId = $request->query('school_id');
        $topicId = $request->query('topic_id');
        $cursor = $request->query('cursor');
        $selectionRevision = $request->query('selection_revision');
        if (($schoolId !== null && (! is_string($schoolId) || ! Str::isUuid($schoolId)))
            || ($topicId !== null && (! is_string($topicId) || $topicId === '' || strlen($topicId) > 128))
            || ($cursor !== null && (! is_string($cursor) || $cursor === '' || strlen($cursor) > 256))
            || ($selectionRevision !== null && (! is_string($selectionRevision) || $selectionRevision === '' || strlen($selectionRevision) > 128))) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_discovery_query']);
        }

        $result = $this->relay->discoverSessions($proof, [
            'school_id' => $schoolId,
            'topic_id' => $topicId,
            'cursor' => $cursor,
            'selection_revision' => $selectionRevision,
        ]);

        return $this->finalizeRelayResult($request, $result);
    }

    public function start(Request $request): JsonResponse
    {
        $allowedKeys = ['operation_id', 'selection_revision', 'school_id', 'topic_id', 'module_id', 'goal', 'mode', 'checkpoint', 'next_step'];
        if ($guard = $this->precheck($request, [], allowBody: true, allowedBodyKeys: $allowedKeys)) {
            return $guard;
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }

        $operationId = $request->input('operation_id');
        $selectionRevision = $request->input('selection_revision');
        $schoolId = $request->input('school_id');
        $topicId = $request->input('topic_id');
        $moduleId = $request->input('module_id');

        if ($schoolId === null || $schoolId === '') {
            return $this->reply('denied', 403, ['reason' => 'private_tutoring_or_null_school_not_authorized']);
        }
        if (! is_string($operationId) || ! Str::isUuid($operationId)
            || ! is_string($selectionRevision) || trim($selectionRevision) === '' || strlen($selectionRevision) > 128
            || ! is_string($schoolId) || ! Str::isUuid($schoolId)
            || ! is_string($topicId) || trim($topicId) === '' || strlen($topicId) > 128
            || ($moduleId !== null && (! is_string($moduleId) || ! Str::isUuid($moduleId)))) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_start_identifiers']);
        }

        try {
            $context = LearningContextPayload::fromInput($request->all(), $allowedKeys);
        } catch (InvalidArgumentException $e) {
            return $this->reply('invalid_input', 422, ['reason' => $e->getMessage()]);
        }

        $digest = $context->digestWithBinding($schoolId, $topicId, $moduleId, $selectionRevision);
        $result = $this->relay->startSession($proof, $operationId, [
            'school_id' => $schoolId,
            'topic_id' => $topicId,
            'module_id' => $moduleId,
            'selection_revision' => $selectionRevision,
            'context' => $context,
        ], $digest);

        if (in_array($result['body']['state'] ?? null, ['ready', 'start_pending'], true)) {
            $this->rememberOperationRef($request, $operationId, $result['body']['session_id'] ?? null, $selectionRevision);
        }

        return $this->finalizeRelayResult($request, $result);
    }

    public function show(Request $request, string $sessionId): JsonResponse
    {
        if ($guard = $this->precheck($request, ['selection_revision'], allowBody: false)) {
            return $guard;
        }
        if (! Str::isUuid($sessionId)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_session_id']);
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }
        $selectionRevision = $request->query('selection_revision');
        if ($selectionRevision !== null && (! is_string($selectionRevision) || $selectionRevision === '' || strlen($selectionRevision) > 128)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_selection_revision']);
        }

        $result = $this->relay->readSession($proof, $sessionId, $selectionRevision);

        return $this->finalizeRelayResult($request, $result);
    }

    public function updateContext(Request $request, string $sessionId): JsonResponse
    {
        $allowedKeys = ['operation_id', 'selection_revision', 'expected_revision', 'goal', 'mode', 'checkpoint', 'next_step'];
        if ($guard = $this->precheck($request, [], allowBody: true, allowedBodyKeys: $allowedKeys)) {
            return $guard;
        }
        if (! Str::isUuid($sessionId)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_session_id']);
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }

        $operationId = $request->input('operation_id');
        $selectionRevision = $request->input('selection_revision');
        $expectedRevision = $request->input('expected_revision');
        if (! is_string($operationId) || ! Str::isUuid($operationId)
            || ! is_string($selectionRevision) || trim($selectionRevision) === '' || strlen($selectionRevision) > 128
            || ! is_int($expectedRevision) || $expectedRevision < 0) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_update_envelope']);
        }

        try {
            $context = LearningContextPayload::fromInput($request->all(), $allowedKeys);
        } catch (InvalidArgumentException $e) {
            return $this->reply('invalid_input', 422, ['reason' => $e->getMessage()]);
        }

        $digest = hash('sha256', json_encode([
            'session_id' => $sessionId,
            'expected_revision' => $expectedRevision,
            'selection_revision' => $selectionRevision,
            'context' => $context->toArray(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $result = $this->relay->updateContext($proof, $sessionId, $operationId, $expectedRevision, $selectionRevision, $context, $digest);
        if (($result['body']['state'] ?? null) === 'saved') {
            $this->rememberOperationRef($request, $operationId, $sessionId, $selectionRevision);
        }

        return $this->finalizeRelayResult($request, $result);
    }

    public function reconcileSession(Request $request, string $sessionId): JsonResponse
    {
        $allowedBody = ['operation_id'];
        if ($guard = $this->precheck($request, ['operation_id'], allowBody: $request->isMethod('POST'), allowedBodyKeys: $allowedBody)) {
            return $guard;
        }
        if (! Str::isUuid($sessionId)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_session_id']);
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }
        $operationId = $request->input('operation_id') ?? $request->query('operation_id');
        if ($operationId !== null && (! is_string($operationId) || ! Str::isUuid($operationId))) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_operation_id']);
        }

        $result = $this->relay->reconcile($proof, $sessionId, $operationId);

        return $this->finalizeRelayResult($request, $result);
    }

    public function reconcileOperation(Request $request, string $operationId): JsonResponse
    {
        if ($guard = $this->precheck($request, [], allowBody: false)) {
            return $guard;
        }
        if (! Str::isUuid($operationId)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_operation_id']);
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }

        $result = $this->relay->reconcile($proof, null, $operationId);

        return $this->finalizeRelayResult($request, $result);
    }

    public function continueSession(Request $request, string $sessionId): JsonResponse
    {
        $allowedKeys = ['operation_id', 'selection_revision'];
        if ($guard = $this->precheck($request, [], allowBody: true, allowedBodyKeys: $allowedKeys)) {
            return $guard;
        }
        if (! Str::isUuid($sessionId)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_session_id']);
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }

        $operationId = $request->input('operation_id');
        $selectionRevision = $request->input('selection_revision');
        if (! is_string($operationId) || ! Str::isUuid($operationId)
            || ! is_string($selectionRevision) || trim($selectionRevision) === '' || strlen($selectionRevision) > 128) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_continuation_envelope']);
        }

        $result = $this->relay->continueTerminalSession($proof, $sessionId, $operationId, $selectionRevision);

        return $this->finalizeRelayResult($request, $result);
    }

    public function requestHandoff(Request $request, string $sessionId): JsonResponse
    {
        $allowedKeys = ['operation_id', 'selection_revision', 'problem_summary'];
        if ($guard = $this->precheck($request, [], allowBody: true, allowedBodyKeys: $allowedKeys)) {
            return $guard;
        }
        if (! Str::isUuid($sessionId)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_session_id']);
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }

        $operationId = $request->input('operation_id');
        $selectionRevision = $request->input('selection_revision');
        if (! is_string($operationId) || ! Str::isUuid($operationId)
            || ! is_string($selectionRevision) || trim($selectionRevision) === '' || strlen($selectionRevision) > 128) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_handoff_envelope']);
        }

        try {
            $summary = LearningContextPayload::normalizeRequiredText($request->input('problem_summary'), 'problem_summary', 1000);
        } catch (InvalidArgumentException $e) {
            return $this->reply('invalid_input', 422, ['reason' => $e->getMessage()]);
        }

        $digest = hash('sha256', json_encode([
            'session_id' => $sessionId,
            'selection_revision' => $selectionRevision,
            'problem_summary' => $summary,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $result = $this->relay->requestHandoff($proof, $sessionId, $operationId, $selectionRevision, $summary, $digest);

        return $this->finalizeRelayResult($request, $result);
    }

    public function handoffStatus(Request $request, string $sessionId, string $operationId): JsonResponse
    {
        if ($guard = $this->precheck($request, [], allowBody: false)) {
            return $guard;
        }
        if (! Str::isUuid($sessionId) || ! Str::isUuid($operationId)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_handoff_identifiers']);
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }

        $result = $this->relay->readHandoffStatus($proof, $sessionId, $operationId);

        return $this->finalizeRelayResult($request, $result);
    }

    /**
     * @param  list<string>  $allowedQueryKeys
     * @param  list<string>  $allowedBodyKeys
     */
    private function precheck(Request $request, array $allowedQueryKeys, bool $allowBody, array $allowedBodyKeys = []): ?JsonResponse
    {
        if (! config('student.auth_enabled') || ! config('student.workspace_enabled', true)) {
            return $this->reply('unavailable', 503);
        }
        if ($this->hasEnclosingTransaction()) {
            return $this->reply('unavailable', 503, ['reason' => 'enclosing_transaction_refused']);
        }

        $queryKeys = array_keys($request->query->all());
        $bodyPayload = $request->isJson() ? $request->json()->all() : $request->request->all();
        $bodyKeys = array_keys(is_array($bodyPayload) ? $bodyPayload : []);
        foreach ([...$queryKeys, ...$bodyKeys] as $key) {
            if (in_array((string) $key, self::FORBIDDEN_AUTHORITY_KEYS, true)) {
                return $this->reply('denied', 422, ['reason' => 'forged_authority_rejected']);
            }
        }
        if (array_diff($queryKeys, $allowedQueryKeys) !== []) {
            return $this->reply('invalid_input', 422, ['reason' => 'unexpected_query_parameters']);
        }
        if (! $allowBody && $bodyKeys !== []) {
            return $this->reply('invalid_input', 422, ['reason' => 'unexpected_request_body']);
        }
        if ($allowBody && array_diff($bodyKeys, $allowedBodyKeys) !== []) {
            return $this->reply('invalid_input', 422, ['reason' => 'unexpected_body_parameters']);
        }

        return null;
    }

    private function authenticateAiProof(Request $request): StudentActorProof|JsonResponse
    {
        $proof = $request->session()->get('identity_proof');
        $cookie = $request->cookies->get('identity_session');
        $cookie = is_string($cookie) && $cookie !== '' ? $cookie : null;

        if (! is_array($proof) || ($proof['audience'] ?? null) !== 'ai' || $cookie === null
            || ! is_string($proof['credential'] ?? null) || $proof['credential'] === ''
            || ! hash_equals($proof['cookie_hash'] ?? '', hash('sha256', $cookie))
            || ! $this->future($proof['expires_at'] ?? null)) {
            $request->session()->forget(['identity_proof', 'workspace_custody']);

            return $this->reply('expired', 401);
        }

        $accountId = is_string($proof['account_id'] ?? null) && Str::isUuid($proof['account_id']) ? $proof['account_id'] : null;

        if (config('student.workspace_validate_identity', false)) {
            $reply = $this->identity->validate('ai', $proof['credential']);
            $facts = $reply?->json('data.result');
            if ($reply?->status() !== 200 || $reply->json('status') !== 'done'
                || $reply->json('outcome') !== null || $reply->json('error') !== null
                || ! is_array($facts) || ! is_string($facts['account_id'] ?? null) || ! Str::isUuid($facts['account_id'])
                || ! is_int($facts['session_revision'] ?? null) || $facts['session_revision'] < 1
                || ! is_int($facts['principal_revision'] ?? null) || $facts['principal_revision'] < 1
                || ! $this->future($facts['expires_at'] ?? null)
                || ($facts['expires_at'] ?? null) !== $proof['expires_at']) {
                $request->session()->forget(['identity_proof', 'workspace_custody']);
                $status = $reply?->status();
                if (in_array($status, [401, 403, 419, 422], true)) {
                    return $this->reply('denied', $status);
                }

                return $this->reply('unavailable', 503);
            }
            $accountId = $facts['account_id'];
        }

        return new StudentActorProof(
            audience: 'ai',
            credential: $proof['credential'],
            expiresAt: $proof['expires_at'],
            cookieHash: $proof['cookie_hash'],
            accountId: $accountId,
        );
    }

    private function finalizeRelayResult(Request $request, array $result): JsonResponse
    {
        $status = (int) ($result['status'] ?? 503);
        $body = is_array($result['body'] ?? null) ? $result['body'] : ['state' => 'unavailable'];
        $state = $body['state'] ?? 'unavailable';

        if (in_array($state, ['expired', 'consent_revoked'], true) || $status === 401) {
            if ($state === 'expired' || $status === 401) {
                $request->session()->forget('identity_proof');
            }
            $request->session()->forget('workspace_custody');
        }

        unset($body['actor_credential'], $body['service_credential'], $body['private_text']);

        return new JsonResponse($body, $status);
    }

    private function rememberOperationRef(Request $request, string $operationId, ?string $sessionId, string $selectionRevision): void
    {
        // SC7: Retain only minimal authenticated operation/session selectors, never sensitive goal/checkpoint text.
        $request->session()->put('workspace_custody', [
            'operation_id' => $operationId,
            'session_id' => $sessionId,
            'selection_revision' => $selectionRevision,
        ]);
    }

    private function hasEnclosingTransaction(): bool
    {
        try {
            $baseline = app()->bound('edufy.wire.transaction_baseline')
                ? (array) app('edufy.wire.transaction_baseline')
                : [];
            foreach (DB::getConnections() as $name => $connection) {
                $base = (int) ($baseline[$name] ?? 0);
                if ($connection->transactionLevel() > $base) {
                    return true;
                }
            }
        } catch (Throwable) {
            // Schema-less BFF with no active DB connections.
        }

        return false;
    }

    private function future(mixed $expires): bool
    {
        if (! is_string($expires) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $expires) !== 1) {
            return false;
        }
        try {
            $date = Carbon::createFromFormat('!Y-m-d\TH:i:s\Z', $expires, 'UTC');

            return $date !== false && $date->format('Y-m-d\TH:i:s\Z') === $expires && $date->greaterThan(now());
        } catch (Throwable) {
            return false;
        }
    }

    private function reply(string $state, int $status, array $facts = []): JsonResponse
    {
        return new JsonResponse(['state' => $state, ...$facts], $status);
    }
}

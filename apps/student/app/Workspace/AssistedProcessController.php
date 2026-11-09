<?php

declare(strict_types=1);

namespace App\Workspace;

use App\Auth\IdentityRelay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Student BFF controller for package-assisted parent and school process proposals, explanations,
 * confirmed actions, and reconciliation (P10 / I34, I45).
 */
final class AssistedProcessController
{
    private const FORBIDDEN_AUTHORITY_KEYS = [
        'actor_id',
        'parent_id',
        'teacher_id',
        'role',
        'roles',
        'permissions',
        'grants',
        'acting_as',
        'actor_credential',
        'service_credential',
        'policy_approved',
        'official_mark_id',
        'official_mark_value',
        'infer_official_grade',
        'internal_teacher_note',
        'peer_comparison_ranking',
    ];

    private const ALLOWED_AUDIENCES = ['parent', 'school_staff', 'student'];

    public function __construct(
        private readonly StudentAssistedProcessRelayPort $relay,
        private readonly IdentityRelay $identity,
    ) {}

    public function showView(Request $request, string $processId): JsonResponse
    {
        $allowedQuery = ['school_id', 'process_kind', 'audience', 'student_id', 'fact_revision'];
        if ($guard = $this->precheck($request, $allowedQuery, allowBody: false)) {
            return $guard;
        }
        if (! Str::isUuid($processId)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_process_id']);
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }

        $schoolId = $request->query('school_id');
        $processKind = $request->query('process_kind');
        $audience = $request->query('audience');
        $studentId = $request->query('student_id');
        $factRevision = $request->query('fact_revision');

        if (! is_string($schoolId) || ! Str::isUuid($schoolId)
            || ! is_string($processKind) || trim($processKind) === '' || strlen($processKind) > 64
            || ! is_string($audience) || ! in_array($audience, self::ALLOWED_AUDIENCES, true)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_assisted_process_query']);
        }
        if ($audience === 'parent' && (! is_string($studentId) || ! Str::isUuid($studentId))) {
            return $this->reply('invalid_input', 422, ['reason' => 'parent_audience_requires_student_id']);
        }
        if ($studentId !== null && (! is_string($studentId) || ! Str::isUuid($studentId))) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_student_id']);
        }
        if ($factRevision !== null && (! is_string($factRevision) || trim($factRevision) === '' || strlen($factRevision) > 128)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_fact_revision']);
        }

        $result = $this->relay->readAssistedProcessView(
            $proof,
            $processId,
            $schoolId,
            $processKind,
            $audience,
            $studentId,
            $factRevision,
        );

        return $this->finalizeRelayResult($request, $result);
    }

    public function confirmAction(Request $request, string $processId): JsonResponse
    {
        $allowedBody = [
            'operation_id',
            'school_id',
            'process_kind',
            'audience',
            'student_id',
            'action_id',
            'fact_revision',
            'proposal_digest',
            'action_payload',
        ];
        if ($guard = $this->precheck($request, [], allowBody: true, allowedBodyKeys: $allowedBody)) {
            return $guard;
        }
        if (! Str::isUuid($processId)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_process_id']);
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }

        $operationId = $request->input('operation_id');
        $schoolId = $request->input('school_id');
        $processKind = $request->input('process_kind');
        $audience = $request->input('audience');
        $studentId = $request->input('student_id');
        $actionId = $request->input('action_id');
        $factRevision = $request->input('fact_revision');
        $proposalDigest = $request->input('proposal_digest');
        $actionPayload = $request->input('action_payload', []);

        if (! is_string($operationId) || ! Str::isUuid($operationId)
            || ! is_string($schoolId) || ! Str::isUuid($schoolId)
            || ! is_string($processKind) || trim($processKind) === '' || strlen($processKind) > 64
            || ! is_string($audience) || ! in_array($audience, self::ALLOWED_AUDIENCES, true)
            || ! is_string($actionId) || trim($actionId) === '' || strlen($actionId) > 128
            || ! is_string($factRevision) || trim($factRevision) === '' || strlen($factRevision) > 128
            || ! is_string($proposalDigest) || trim($proposalDigest) === '' || strlen($proposalDigest) > 128
            || ! is_array($actionPayload)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_assisted_action_envelope']);
        }
        if ($audience === 'parent' && (! is_string($studentId) || ! Str::isUuid($studentId))) {
            return $this->reply('invalid_input', 422, ['reason' => 'parent_audience_requires_student_id']);
        }
        foreach (array_keys($actionPayload) as $nestedKey) {
            if (in_array((string) $nestedKey, self::FORBIDDEN_AUTHORITY_KEYS, true)) {
                return $this->reply('denied', 422, ['reason' => 'forged_authority_or_grade_inference_rejected']);
            }
        }

        $digest = hash('sha256', json_encode([
            'process_id' => $processId,
            'school_id' => $schoolId,
            'process_kind' => $processKind,
            'audience' => $audience,
            'student_id' => $studentId,
            'action_id' => $actionId,
            'fact_revision' => $factRevision,
            'proposal_digest' => $proposalDigest,
            'action_payload' => $actionPayload,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $result = $this->relay->confirmAssistedProcessAction($proof, $processId, $operationId, [
            'school_id' => $schoolId,
            'process_kind' => $processKind,
            'audience' => $audience,
            'student_id' => $studentId,
            'action_id' => $actionId,
            'fact_revision' => $factRevision,
            'proposal_digest' => $proposalDigest,
            'action_payload' => $actionPayload,
        ], $digest);

        return $this->finalizeRelayResult($request, $result);
    }

    public function reconcileAction(Request $request, string $processId, string $operationId): JsonResponse
    {
        if ($guard = $this->precheck($request, [], allowBody: false)) {
            return $guard;
        }
        if (! Str::isUuid($processId) || ! Str::isUuid($operationId)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_reconcile_identifiers']);
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }

        $result = $this->relay->reconcileAssistedProcessAction($proof, $processId, $operationId);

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

        unset($body['actor_credential'], $body['service_credential'], $body['private_text'], $body['internal_teacher_note']);

        return new JsonResponse($body, $status);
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

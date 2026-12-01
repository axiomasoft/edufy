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
 * Student BFF controller for end-to-end text learning journey turns, history, and runtime continuation (I32, I33).
 */
final class TextJourneyController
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
        'deployment_id',
        'profile_digest',
        'material_digest',
    ];

    public function __construct(
        private readonly StudentTextJourneyRelayPort $relay,
        private readonly IdentityRelay $identity,
    ) {}

    public function submitTurn(Request $request, string $sessionId): JsonResponse
    {
        $allowedKeys = ['operation_id', 'school_id', 'selection_revision', 'turn_sequence', 'message_text', 'expected_context_revision', 'service_context'];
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
        $schoolId = $request->input('school_id');
        $selectionRevision = $request->input('selection_revision');
        $turnSequence = $request->input('turn_sequence');
        $expectedContextRevision = $request->input('expected_context_revision', 1);
        $serviceContext = $request->input('service_context', 'school_lesson');

        if (! is_string($operationId) || ! Str::isUuid($operationId)
            || ! is_string($schoolId) || ! Str::isUuid($schoolId)
            || ! is_string($selectionRevision) || trim($selectionRevision) === '' || strlen($selectionRevision) > 128
            || ! is_int($turnSequence) || $turnSequence < 1
            || ! is_int($expectedContextRevision) || $expectedContextRevision < 0
            || ! in_array($serviceContext, ['school_lesson', 'home_homework'], true)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_turn_envelope']);
        }

        try {
            $messageText = LearningContextPayload::normalizeRequiredText($request->input('message_text'), 'message_text', 2000);
        } catch (InvalidArgumentException $e) {
            return $this->reply('invalid_input', 422, ['reason' => $e->getMessage()]);
        }

        $payload = [
            'school_id' => $schoolId,
            'selection_revision' => $selectionRevision,
            'turn_sequence' => $turnSequence,
            'message_text' => $messageText,
            'expected_context_revision' => $expectedContextRevision,
        ];
        if ($serviceContext === 'home_homework') {
            $payload['service_context'] = $serviceContext;
        }
        $digest = hash('sha256', json_encode(['session_id' => $sessionId, ...$payload],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $result = $this->relay->submitTurn($proof, $sessionId, $operationId, $payload, $digest);

        if (in_array($result['body']['state'] ?? null, ['turn_completed', 'turn_pending'], true)) {
            $request->session()->put('workspace_custody', [
                'operation_id' => $operationId,
                'session_id' => $sessionId,
                'selection_revision' => $selectionRevision,
            ]);
        }

        return $this->finalizeRelayResult($request, $result);
    }

    public function history(Request $request, string $sessionId): JsonResponse
    {
        if ($guard = $this->precheck($request, ['after_turn', 'selection_revision'], allowBody: false)) {
            return $guard;
        }
        if (! Str::isUuid($sessionId)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_session_id']);
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }

        $afterTurnRaw = $request->query('after_turn');
        $afterTurn = null;
        if ($afterTurnRaw !== null) {
            if (! is_string($afterTurnRaw) || preg_match('/^\d+$/D', $afterTurnRaw) !== 1) {
                return $this->reply('invalid_input', 422, ['reason' => 'invalid_after_turn']);
            }
            $afterTurn = (int) $afterTurnRaw;
        }
        $selectionRevision = $request->query('selection_revision');
        if ($selectionRevision !== null && (! is_string($selectionRevision) || $selectionRevision === '' || strlen($selectionRevision) > 128)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_selection_revision']);
        }

        $result = $this->relay->readTurnHistory($proof, $sessionId, $afterTurn, $selectionRevision);

        return $this->finalizeRelayResult($request, $result);
    }

    public function turnStatus(Request $request, string $sessionId, string $operationId): JsonResponse
    {
        if ($guard = $this->precheck($request, [], allowBody: false)) {
            return $guard;
        }
        if (! Str::isUuid($sessionId) || ! Str::isUuid($operationId)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_turn_status_identifiers']);
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }

        $result = $this->relay->readTurnStatus($proof, $sessionId, $operationId);

        return $this->finalizeRelayResult($request, $result);
    }

    public function continueRuntime(Request $request, string $sessionId): JsonResponse
    {
        $allowedKeys = ['operation_id', 'selection_revision', 'expected_turn_sequence'];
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
        $expectedTurnSequence = $request->input('expected_turn_sequence', 0);
        if (! is_string($operationId) || ! Str::isUuid($operationId)
            || ! is_string($selectionRevision) || trim($selectionRevision) === '' || strlen($selectionRevision) > 128
            || ! is_int($expectedTurnSequence) || $expectedTurnSequence < 0) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_runtime_continuation_envelope']);
        }

        $result = $this->relay->continueRuntimeSession($proof, $sessionId, $operationId, $selectionRevision, $expectedTurnSequence);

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

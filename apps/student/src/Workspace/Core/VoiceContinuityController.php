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
 * Student BFF controller for live voice continuity, playout/interrupt testimony,
 * revoke, and conservative transcript projection (I42 / H11).
 */
final class VoiceContinuityController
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
        'heard_text',
        'spoken_text',
        'voice_consent_granted',
    ];

    public function __construct(
        private readonly StudentVoiceContinuityRelayPort $relay,
        private readonly IdentityRelay $identity,
    ) {}

    public function submitUtterance(Request $request, string $sessionId): JsonResponse
    {
        $allowed = ['operation_id', 'school_id', 'input_key', 'input_item_id', 'audio_hash', 'final_segments', 'is_interim', 'auth_revision', 'context_revision', 'service_context'];
        if ($guard = $this->precheck($request, [], allowBody: true, allowedBodyKeys: $allowed)) {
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
        $inputKey = $request->input('input_key');
        $inputItemId = $request->input('input_item_id');
        $audioHash = $request->input('audio_hash');
        $finalSegments = $request->input('final_segments', []);
        $isInterim = (bool) $request->input('is_interim', false);
        $authRevision = (int) $request->input('auth_revision', 1);
        $contextRevision = (int) $request->input('context_revision', 1);
        $serviceContext = $request->input('service_context', 'school_lesson');

        if (! is_string($operationId) || ! Str::isUuid($operationId)
            || ! is_string($schoolId) || ! Str::isUuid($schoolId)
            || ! is_string($inputKey) || trim($inputKey) === ''
            || ! is_string($inputItemId) || trim($inputItemId) === ''
            || ! is_string($audioHash) || preg_match('/^sha-256:[0-9a-f]{64}$/', $audioHash) !== 1
            || ! is_array($finalSegments) || $finalSegments === []
            || ! in_array($serviceContext, ['school_lesson', 'home_homework'], true)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_voice_utterance_envelope']);
        }
        if ($isInterim) {
            return $this->reply('invalid_input', 422, ['reason' => 'interim_voice_segment_cannot_create_turn']);
        }

        $payload = [
            'school_id' => $schoolId,
            'input_key' => $inputKey,
            'input_item_id' => $inputItemId,
            'audio_hash' => $audioHash,
            'final_segments' => $finalSegments,
            'auth_revision' => $authRevision,
            'context_revision' => $contextRevision,
        ];
        if ($serviceContext === 'home_homework') {
            $payload['service_context'] = $serviceContext;
        }
        $digest = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $result = $this->relay->submitVoiceUtterance($proof, $sessionId, $operationId, $payload, $digest);

        return $this->finalizeRelayResult($request, $result);
    }

    public function reportPlayout(Request $request, string $sessionId): JsonResponse
    {
        $allowed = ['operation_id', 'school_id', 'utterance_id', 'binding_key', 'receipt_key', 'kind', 'portions', 'interrupted_at_ms', 'generation_epoch', 'closure_revision', 'revision'];
        if ($guard = $this->precheck($request, [], allowBody: true, allowedBodyKeys: $allowed)) {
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
        $utteranceId = $request->input('utterance_id');
        $bindingKey = $request->input('binding_key');
        $receiptKey = $request->input('receipt_key');
        $kind = $request->input('kind');
        $portions = $request->input('portions', []);
        $interruptedAtMs = $request->input('interrupted_at_ms');
        $generationEpoch = (int) $request->input('generation_epoch', 1);
        $closureRevision = (int) $request->input('closure_revision', 0);
        $revision = (int) $request->input('revision', 1);

        if (! is_string($operationId) || ! Str::isUuid($operationId)
            || ! is_string($schoolId) || ! Str::isUuid($schoolId)
            || ! is_string($utteranceId) || trim($utteranceId) === ''
            || ! is_string($bindingKey) || trim($bindingKey) === ''
            || ! is_string($receiptKey) || trim($receiptKey) === ''
            || ! in_array($kind, ['displayed', 'played', 'interrupted'], true)
            || ! is_array($portions)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_playout_receipt_envelope']);
        }
        if ($kind === 'interrupted' && (! is_int($interruptedAtMs) || $interruptedAtMs < 0)) {
            return $this->reply('invalid_input', 422, ['reason' => 'interrupted_requires_interrupted_at_ms']);
        }

        $payload = [
            'school_id' => $schoolId,
            'utterance_id' => $utteranceId,
            'binding_key' => $bindingKey,
            'receipt_key' => $receiptKey,
            'kind' => $kind,
            'portions' => $portions,
            'interrupted_at_ms' => $interruptedAtMs,
            'generation_epoch' => $generationEpoch,
            'closure_revision' => $closureRevision,
            'revision' => $revision,
        ];
        $digest = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $result = $this->relay->reportPlayoutOrInterrupt($proof, $sessionId, $operationId, $payload, $digest);

        return $this->finalizeRelayResult($request, $result);
    }

    public function revokeVoice(Request $request, string $sessionId): JsonResponse
    {
        $allowed = ['operation_id', 'school_id', 'target_key', 'reason', 'expected_revision'];
        if ($guard = $this->precheck($request, [], allowBody: true, allowedBodyKeys: $allowed)) {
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
        $targetKey = $request->input('target_key');
        $reason = $request->input('reason');
        $expectedRevision = (int) $request->input('expected_revision', 0);

        if (! is_string($operationId) || ! Str::isUuid($operationId)
            || ! is_string($schoolId) || ! Str::isUuid($schoolId)
            || ! is_string($targetKey) || trim($targetKey) === ''
            || ! in_array($reason, ['source_revoked', 'response_superseded', 'session_closed', 'consent_withdrawn'], true)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_voice_revoke_envelope']);
        }

        $payload = [
            'school_id' => $schoolId,
            'target_key' => $targetKey,
            'reason' => $reason,
            'expected_revision' => $expectedRevision,
        ];
        $digest = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $result = $this->relay->revokeVoiceContinuity($proof, $sessionId, $operationId, $payload, $digest);

        return $this->finalizeRelayResult($request, $result);
    }

    public function readProjection(Request $request, string $sessionId): JsonResponse
    {
        if ($guard = $this->precheck($request, [], allowBody: false)) {
            return $guard;
        }
        if (! Str::isUuid($sessionId)) {
            return $this->reply('invalid_input', 422, ['reason' => 'invalid_session_id']);
        }
        $proof = $this->authenticateAiProof($request);
        if ($proof instanceof JsonResponse) {
            return $proof;
        }

        $result = $this->relay->readVoiceTranscriptProjection($proof, $sessionId);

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
                || ! is_array($facts) || ! is_string($facts['account_id'] ?? null)) {
                $request->session()->forget(['identity_proof', 'workspace_custody']);

                return $this->reply('denied', 403);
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

        unset($body['actor_credential'], $body['service_credential']);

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

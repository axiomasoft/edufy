<?php

declare(strict_types=1);

namespace App\Workspace\Live;

use App\Auth\IdentityRelay;
use App\Workspace\LearningContextPayload;
use App\Workspace\StudentActorProof;
use App\Workspace\StudentWorkspaceRelayPort;
use Closure;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireConfigurationError;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final readonly class HttpStudentWorkspaceRelay implements StudentWorkspaceRelayPort
{
    public function __construct(private StudentWireRelay $wire) {}

    public function readContext(StudentActorProof $proof, array $selectors): array
    {
        $schoolId = $selectors['school_id'] ?? null;
        $context = $this->wire->actorContext($proof, $schoolId);
        if ($context['status'] !== 200) {
            return $context;
        }
        $schoolId ??= $context['body']['memberships'][0]['school_id'] ?? null;
        if ($schoolId === null) {
            return ['status' => 200, 'body' => ['state' => 'no_school', 'actor_context' => $context['body']]];
        }
        if (! in_array($schoolId, array_column($context['body']['memberships'], 'school_id'), true)) {
            return ['status' => 403, 'body' => ['state' => 'denied']];
        }

        $school = $this->wire->call('school.structure.read', ['school_id' => $schoolId, 'include' => ['school']], $schoolId);
        if ($school['status'] !== 200) {
            return $school;
        }
        $entitlements = $this->wire->entitlements($schoolId);
        if ($entitlements['status'] !== 200) {
            return $entitlements;
        }

        $this->wire->remember('active', 'school', $schoolId);

        return ['status' => 200, 'body' => [
            'state' => 'ready',
            'school_id' => $schoolId,
            'selection_revision' => $context['body']['decision_version'],
            'actor_context' => $context['body'],
            'school' => $school['body']['school'],
            'features' => $entitlements['body']['features'],
            'wallets' => $entitlements['body']['wallets'],
        ]];
    }

    public function discoverSessions(StudentActorProof $proof, array $query): array
    {
        return $this->wire->workspace('ai.learning_sessions.list', $query, $proof, $query['school_id'] ?? null);
    }

    public function startSession(StudentActorProof $proof, string $operationId, array $payload, string $bodyDigest): array
    {
        return $this->wire->workspace('ai.learning_sessions.create', [
            'school_id' => $payload['school_id'], 'topic_id' => $payload['topic_id'],
            'module_id' => $payload['module_id'] ?? null, 'selection_revision' => $payload['selection_revision'],
            'service_context' => $payload['service_context'] ?? 'school_lesson',
            'context_payload' => $payload['context']->toArray(), 'body_digest' => $bodyDigest,
        ], $proof, $payload['school_id'], $operationId);
    }

    public function readSession(StudentActorProof $proof, string $sessionId, ?string $selectionRevision): array
    {
        return $this->wire->workspace('ai.learning_sessions.read', [
            'session_id' => $sessionId, 'selection_revision' => $selectionRevision,
        ], $proof);
    }

    public function updateContext(StudentActorProof $proof, string $sessionId, string $operationId, int $expectedRevision,
        string $selectionRevision, LearningContextPayload $context, string $bodyDigest): array
    {
        return $this->wire->workspace('ai.learning_sessions.update_context', [
            'session_id' => $sessionId, 'expected_revision' => $expectedRevision, 'selection_revision' => $selectionRevision,
            'context_payload' => $context->toArray(), 'body_digest' => $bodyDigest,
        ], $proof, operationId: $operationId);
    }

    public function reconcile(StudentActorProof $proof, ?string $sessionId, ?string $operationId): array
    {
        return $this->wire->workspace('ai.learning_sessions.reconcile', [
            'session_id' => $sessionId, 'target_operation_id' => $operationId,
        ], $proof);
    }

    public function continueTerminalSession(StudentActorProof $proof, string $sessionId, string $operationId, string $selectionRevision): array
    {
        return $this->wire->workspace('ai.learning_sessions.continue', [
            'session_id' => $sessionId, 'selection_revision' => $selectionRevision,
        ], $proof, operationId: $operationId);
    }

    public function requestHandoff(StudentActorProof $proof, string $sessionId, string $operationId,
        string $selectionRevision, string $problemSummary, string $bodyDigest): array
    {
        return $this->wire->workspace('ai.learning_sessions.handoff', [
            'session_id' => $sessionId, 'selection_revision' => $selectionRevision,
            'reason' => $problemSummary, 'body_digest' => $bodyDigest,
        ], $proof, operationId: $operationId);
    }

    public function readHandoffStatus(StudentActorProof $proof, string $sessionId, string $operationId): array
    {
        return $this->wire->workspace('ai.learning_sessions.handoff_status', [
            'session_id' => $sessionId, 'target_operation_id' => $operationId,
        ], $proof);
    }
}

/** Shared wire envelope and browser-side custody of owner selectors. */
final readonly class StudentWireRelay
{
    public const array CONTEXTS = ['school_lesson', 'home_homework'];

    public const array FEATURES = ['ai.credits', 'student_tutor_turn'];

    /** @param Closure(string): WireClient $client */
    public function __construct(private Closure $client, private IdentityRelay $identity) {}

    public function call(string $operation, array $payload, ?string $schoolId, ?StudentActorProof $proof = null,
        ?string $operationId = null): array
    {
        [$owner, $purpose] = explode('.', $operation, 2);
        try {
            $proof ??= $this->identity->principal(request(), $owner);
            if ($proof->audience !== $owner) {
                return ['status' => 403, 'body' => ['state' => 'denied']];
            }
            $result = ($this->client)($owner)->call($operation, $payload, new CallContext(
                $operationId ?? CallContext::uuid(), CallContext::uuid(),
                ['type' => $schoolId === null ? 'platform' : 'school', 'owner' => $owner, 'id' => $schoolId, 'purpose' => $purpose],
                actorCredential: $proof->credential,
            ));
        } catch (HttpExceptionInterface $error) {
            return self::failure($error->getStatusCode());
        } catch (WireConfigurationError) {
            return self::failure(503);
        }
        if (! $result->ok()) {
            if ($result->error === ErrorCode::Forbidden && in_array('consent_revoked', array_column($result->details, 'reason'), true)) {
                return ['status' => 403, 'body' => ['state' => 'consent_revoked', 'reason' => 'personal_data_consent_required']];
            }

            return self::failure($result->error?->http() ?? 503);
        }

        $body = $result->data['result'] ?? [];
        if ($result->replayed && array_key_exists('replayed', $body)) {
            $body['replayed'] = true;
        }

        return ['status' => $result->httpStatus, 'body' => $body];
    }

    public function workspace(string $operation, array $payload, StudentActorProof $proof, ?string $schoolId = null,
        ?string $operationId = null): array
    {
        $sessionId = $payload['session_id'] ?? null;
        $targetId = $payload['target_operation_id'] ?? null;
        $schoolId ??= $this->selector('sessions', $sessionId) ?? $this->selector('operations', $targetId);
        if ($schoolId === null) {
            $context = $this->actorContext($proof, null);
            if ($context['status'] !== 200) {
                return $context;
            }
            $schools = array_unique(array_column($context['body']['memberships'], 'school_id'));
            $active = $this->selector('active', 'school');
            if ($active !== null && in_array($active, $schools, true)) {
                $schools = [$active];
            }
            if (count($schools) !== 1) {
                return ['status' => 422, 'body' => ['state' => 'invalid_input', 'reason' => 'school_selection_required']];
            }
            $schoolId = reset($schools);
        }
        if ($operation === 'ai.learning_sessions.list') {
            $payload['school_id'] = $schoolId;
        }
        $reply = $this->call($operation, array_filter($payload, static fn ($value) => $value !== null), $schoolId, $proof, $operationId);
        if ($reply['status'] < 300) {
            $this->remember('active', 'school', $schoolId);
            $this->remember('sessions', $reply['body']['session_id'] ?? $sessionId, $schoolId);
            $this->remember('operations', $operationId, $schoolId);
            foreach ($reply['body']['sessions'] ?? [] as $session) {
                $this->remember('sessions', $session['session_id'], $schoolId);
            }
        }

        return $reply;
    }

    public function actorContext(StudentActorProof $proof, ?string $schoolId): array
    {
        if ($proof->accountId === null) {
            return self::failure(401);
        }

        return $this->call('school.actor_context.resolve', [
            'actor_id' => $proof->accountId, 'school_id' => $schoolId, 'permissions' => [], 'purpose' => 'student.workspace',
        ], $schoolId);
    }

    public function entitlements(string $schoolId, ?StudentActorProof $proof = null): array
    {
        try {
            $proof ??= $this->identity->principal(request(), 'commerce');
        } catch (HttpExceptionInterface $error) {
            return self::failure($error->getStatusCode());
        }

        return $this->call('commerce.entitlements.check_many', [
            'actor_ref' => 'user:'.$proof->accountId, 'beneficiary_ref' => 'student:'.$proof->accountId,
            'school_id' => $schoolId, 'service_contexts' => self::CONTEXTS, 'feature_keys' => self::FEATURES, 'include_wallets' => true,
        ], $schoolId, $proof);
    }

    public function selector(string $kind, ?string $id): ?string
    {
        $request = request();

        return $id !== null && $request instanceof Request && $request->hasSession()
            ? $request->session()->get('student_wire.'.$kind.'.'.$id) : null;
    }

    public function remember(string $kind, ?string $id, string $schoolId): void
    {
        $request = request();
        if ($id !== null && $request instanceof Request && $request->hasSession()) {
            $key = 'student_wire.'.$kind;
            $request->session()->put($key, array_slice([$id => $schoolId] + $request->session()->get($key, []), 0, 100, true));
        }
    }

    private static function failure(int $status): array
    {
        return ['status' => $status, 'body' => ['state' => match ($status) {
            401 => 'expired', 403, 419 => 'denied', 404 => 'not_found', 409 => 'conflict',
            422 => 'invalid_input', default => 'unavailable',
        }]];
    }
}

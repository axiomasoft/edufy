<?php

declare(strict_types=1);

namespace AiCore\Presentation\Internal;

use AiCore\Application\Interactive\Consent\InteractiveConsentGate;
use AiCore\Application\Interactive\StartSession;
use AiCore\Application\Lessons\SessionLearningContext;
use AiCore\Application\Observations\LearningHumanHandoff;
use AiCore\Application\Ports\Identity\ActorPrincipal;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use AiCore\Application\Voice\CoordinateLiveVoiceContinuity;
use AiCore\Application\Workspace\StudentWorkspaceOperations;
use AiCore\Contracts\Observations\HumanHandoffReceiverPort;
use AiCore\Contracts\TopicRef;
use AiCore\Contracts\TopicResolutionPort;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Lessons\LearningContext;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\RunRequestAdmission;
use AiCore\Domain\Models\WireCommand;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\WireException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Ramsey\Uuid\Uuid;

final readonly class StudentWorkspaceHandlers
{
    /** @var array<string, array{string, bool}> */
    public const array OPERATIONS = StudentWorkspaceOperations::OPERATIONS;

    public function __construct(
        private TenantContext $tenant,
        private ActorPrincipal $principals,
        private SchoolMembershipReader $memberships,
        private InteractiveConsentGate $consent,
        private IdempotencyRegistry $outcomes,
    ) {}

    public function __invoke(Request $request, ContractCatalog $catalog, CredentialStore $credentials): JsonResponse
    {
        $registry = new HandlerRegistry($catalog, 'ai');
        $this->bind($registry);

        return (new AiWireController(new WireKernel($catalog, 'ai', $credentials, $registry, $this->outcomes)))($request);
    }

    public function bind(HandlerRegistry $registry): void
    {
        foreach (self::OPERATIONS as $path => [$method, $command]) {
            $operation = 'ai.'.str_replace(['-', '/'], ['_', '.'], $path);
            $actors = new \WeakMap;
            $prepared = new \WeakMap;
            $registry->bind(
                $operation,
                fn (OperationRequest $request): HandlerResult => $command
                    ? $prepared[$request] : $this->handle($method, $request, $this->actor($request)),
                authorize: $command ? function (OperationRequest $request) use ($actors): string {
                    $actors[$request] = $this->actor($request);

                    return $this->binding($request, $actors[$request]);
                } : null,
                prepare: $command ? function (OperationRequest $request) use ($prepared, $actors, $method): void {
                    $prepared[$request] = $this->handle($method, $request, $actors[$request]);
                } : null,
                scope: function (OperationRequest $request, \Closure $dispatch) use ($command) {
                    $school = RunScope::key($request);
                    if ($school->type !== 'school' || ! Str::isUuid($school->id ?? '')
                        || ($request->payload['school_id'] ?? $school->id) !== $school->id) {
                        throw new WireException(ErrorCode::Forbidden);
                    }

                    return $this->tenant->runFor($school, fn () => $command
                        ? $this->serializeCommand($request->caller->service.':'.strtolower($request->operationId),
                            str_starts_with($request->operation->id, 'ai.voice.')
                                ? fn () => $this->serializeCommand('voice-session:'.strtolower($request->payload['session_id']), $dispatch)
                                : $dispatch)
                        : $dispatch());
                },
            );
        }
    }

    /** Serialize preparation, which can include owner calls and must precede the wire transaction. */
    private function serializeCommand(string $key, \Closure $dispatch): mixed
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return $dispatch();
        }
        $lock = [$key];
        if (! DB::scalar('SELECT pg_try_advisory_lock(hashtextextended(?, 9201))', $lock)) {
            throw new WireException(ErrorCode::CommandInProgress);
        }
        try {
            return $dispatch();
        } finally {
            DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 9201))', $lock);
        }
    }

    private function actor(OperationRequest $request): string
    {
        $school = $request->scope['id'];
        $actor = $this->principals->accountId($request->actorCredential, $school, $request->operation->id);
        if (! $this->memberships->inSchool($actor, $school)->student) {
            throw new WireException(ErrorCode::Forbidden);
        }
        // Revocation and playout receipts may need to close an already-open source after consent changes.
        if (! in_array($request->operation->id, ['ai.voice.revoke', 'ai.voice.playout'], true)) {
            $this->assertConsent(fn () => $this->consent->assertBaseConsent($actor, $school));
        }
        if ($request->operation->id === 'ai.voice.utterance') {
            $this->assertConsent(fn () => $this->consent->assertVoiceProcessing($actor));
        }
        if (isset($request->payload['session_id'])) {
            $this->session($request, $actor);
        }

        return $actor;
    }

    private function assertConsent(\Closure $check): void
    {
        try {
            $check();
        } catch (ValidationException) {
            throw new WireException(ErrorCode::Forbidden, [['reason' => 'consent_revoked']]);
        }
    }

    private function binding(OperationRequest $request, string $actor): string
    {
        return 'ai.student_workspace:'.$request->scope['id'].':'.$actor;
    }

    private function handle(string $method, OperationRequest $request, string $actor): HandlerResult
    {
        try {
            $result = match ($method) {
                'listSessions' => $this->listSessions($request, $actor),
                'createSession' => $this->createSession($request, $actor),
                'readSession' => $this->readSession($request, $actor),
                'updateContext' => $this->updateContext($request, $actor),
                'reconcileSession' => $this->reconcileSession($request, $actor),
                'continueSession' => $this->continueSession($request, $actor),
                'handoff' => $this->handoff($request, $actor),
                'handoffStatus' => $this->handoffStatus($request, $actor),
                'listTurns' => $this->listTurns($request, $actor),
                'turnStatus' => $this->turnStatus($request, $actor),
                'continueTurns' => $this->continueTurns($request, $actor),
                'utterance' => $this->utterance($request, $actor),
                'playout' => $this->playout($request, $actor),
                'revoke' => $this->revoke($request, $actor),
                'transcript' => $this->transcript($request, $actor),
                default => throw new InvalidArgumentException('Unknown workspace operation.'),
            };

            return new HandlerResult(['result' => $result]);
        } catch (AuthorizationException|ValidationException) {
            throw new WireException(ErrorCode::Forbidden);
        } catch (CapabilityUnavailable) {
            throw new WireException(ErrorCode::Unavailable);
        } catch (InvalidArgumentException) {
            throw new WireException(ErrorCode::Invalid);
        } catch (LogicException $error) {
            if ($method !== 'utterance' || $error->getMessage() !== 'PAID_VOICE_DISABLED_V1') {
                throw $error;
            }
            throw new WireException(ErrorCode::Forbidden, [['reason' => 'PAID_VOICE_DISABLED_V1']]);
        }
    }

    private function sessions(OperationRequest $request, string $actor): Builder
    {
        return AiSession::query()->where('ai_sessions.school_id', $request->scope['id'])
            ->where('student_id', $actor)->where('initiated_by', $actor);
    }

    private function session(OperationRequest $request, string $actor): AiSession
    {
        return $this->sessions($request, $actor)->whereKey($request->payload['session_id'])->first()
            ?? throw new WireException(ErrorCode::NotFound);
    }

    private function listSessions(OperationRequest $request, string $actor): array
    {
        $query = $this->sessions($request, $actor)->orderBy('id');
        if (isset($request->payload['cursor'])) {
            $query->where('id', '>', $request->payload['cursor']);
        }
        if (isset($request->payload['topic_id'])) {
            $topic = $this->topic($request->payload['topic_id']);
            $query->where('kb_topic_id', $topic->id);
        }
        $rows = $query->limit(51)->get();
        $page = $rows->take(50);

        return ['state' => 'ready', 'sessions' => $page->map($this->projection(...))->all(),
            'next_cursor' => $rows->count() > 50 ? $page->last()->id : null];
    }

    private function createSession(OperationRequest $request, string $actor): array
    {
        $payload = $request->payload;
        if ($payload['service_context'] !== 'school_lesson') {
            throw new WireException(ErrorCode::Forbidden);
        }
        $context = LearningContext::fromArray($payload['context_payload']);
        $session = $this->start($request, $actor, $payload['topic_id'] ?? null, $payload['module_id'] ?? null, $context);

        return [...$this->projection($session), 'operation_id' => $request->operationId];
    }

    private function topic(string $id): TopicRef
    {
        $topics = app(TopicResolutionPort::class);

        return (Str::isUuid($id) ? $topics->resolveById($id) : $topics->resolveByKey($id))
            ?? throw new WireException(ErrorCode::NotFound);
    }

    private function start(OperationRequest $request, string $actor, ?string $topic, ?string $module, ?LearningContext $context): AiSession
    {
        // StartSession commits its transition after making owner observations in Tx0.
        // Persist the command binding in that transition before doing further owner IO.
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL,
            'edufy/ai/student-workspace/'.$request->caller->service.'/'.strtolower($request->operationId))->toString();
        $fingerprint = $request->fingerprint?->forActor($actor)->forStorage()
            ?? throw new LogicException('Missing workspace command fingerprint.');
        $sessions = $this->sessions($request, $actor)->whereKey($id);
        $session = $sessions->first();
        if ($session === null) {
            $existing = AiSession::query()->where('ai_sessions.school_id', $request->scope['id'])->whereKey($id)->exists();
            if ($existing) {
                throw new WireException(ErrorCode::Conflict);
            }
            try {
                app(StartSession::class)->execute(
                    studentId: $actor, schoolId: $request->scope['id'],
                    topicKey: $topic === null ? null : $this->topic($topic)->topicKey, contentModuleId: $module,
                    actorId: $actor, sessionId: $id, startFingerprint: $fingerprint,
                );
            } catch (UniqueConstraintViolationException $error) {
                if (str_contains($error->getMessage(), '"ai_sessions_pkey"')) {
                    throw new WireException(ErrorCode::Conflict);
                }
                throw $error;
            }
            $session = $sessions->firstOrFail();
        }
        if ($session->start_fingerprint !== $fingerprint) {
            throw new WireException(ErrorCode::Conflict);
        }
        if ($context !== null && $session->learning_context_revision === 0) {
            app(SessionLearningContext::class)->update($id, $request->actorCredential, 0, $context);

            return $sessions->firstOrFail();
        }

        return $session;
    }

    private function readSession(OperationRequest $request, string $actor): array
    {
        return $this->projection($this->session($request, $actor));
    }

    private function updateContext(OperationRequest $request, string $actor): array
    {
        $session = $this->session($request, $actor);
        $this->assertSelection($session, $request);
        try {
            $payload = $request->payload;
            app(SessionLearningContext::class)->update($session->id, $request->actorCredential,
                $payload['expected_revision'], LearningContext::fromArray($payload['context_payload']));
        } catch (LogicException $error) {
            if ($error instanceof InvalidArgumentException) {
                throw $error;
            }
            throw new WireException(ErrorCode::StaleRevision);
        }

        return [...$this->projection($session->refresh()), 'operation_id' => $request->operationId];
    }

    private function reconcileSession(OperationRequest $request, string $actor): array
    {
        $target = $request->payload['target_operation_id'] ?? null;
        if ($target === null) {
            $session = $this->session($request, $actor);

            return [...$this->projection($session), 'operation_id' => $session->closure_operation_id];
        }
        $stored = $this->receipt($request, $actor, $target);
        $session = $this->sessions($request, $actor)->whereKey($stored['session_id'])->first();
        if ($session === null) {
            throw new WireException(ErrorCode::NotFound);
        }

        return [...$this->projection($session), 'operation_id' => $target];
    }

    private function continueSession(OperationRequest $request, string $actor): array
    {
        $predecessor = $this->session($request, $actor);
        $this->assertSelection($predecessor, $request);
        if ($predecessor->status === AiSessionStatus::Active) {
            throw new WireException(ErrorCode::Conflict);
        }
        $context = $predecessor->learning_context === null ? null : LearningContext::fromArray($predecessor->learning_context);
        $successor = $this->start($request, $actor, $predecessor->kb_topic_id, $predecessor->cnt_module_id, $context);

        return [...$this->projection($successor), 'predecessor_session_id' => $predecessor->id, 'operation_id' => $request->operationId];
    }

    private function handoff(OperationRequest $request, string $actor): array
    {
        $session = $this->session($request, $actor);
        $this->assertSelection($session, $request);
        $recipient = config('aicore.student_handoff_recipients.'.$session->school_id);
        if (! is_string($recipient) || ! Str::isUuid($recipient)) {
            throw new WireException(ErrorCode::Unavailable);
        }
        $handoff = app(LearningHumanHandoff::class);
        $draft = $handoff->prepareHandoff([
            'handoff_key' => $request->operationId, 'session_id' => $session->id, 'student_id' => $actor, 'actor_id' => $actor,
            'school_id' => $session->school_id, 'recipient_id' => $recipient, 'problem' => $request->payload['reason'] ?? '',
        ]);
        $outcome = $handoff->confirmAndDispatchHandoff($actor, $request->operationId, $draft['confirmation_digest'], $draft['tenant_scope']);

        return $this->handoffProjection($session->id, $request->operationId, $outcome['state']);
    }

    private function handoffStatus(OperationRequest $request, string $actor): array
    {
        $target = $request->payload['target_operation_id'];
        $stored = $this->receipt($request, $actor, $target);
        if (($stored['handoff_id'] ?? null) !== $target) {
            throw new WireException(ErrorCode::NotFound);
        }
        $current = app(HumanHandoffReceiverPort::class)->queryHandoffStatus($target);

        return $this->handoffProjection($stored['session_id'], $target,
            $current['state'] === 'absent' ? $stored['handoff_status'] : $current['state']);
    }

    private function handoffProjection(string $sessionId, string $operationId, string $status): array
    {
        $status = in_array($status, ['receiver_persisted', 'human_acknowledged', 'withdrawn', 'rejected'], true) ? $status : 'requested';

        return ['session_id' => $sessionId, 'operation_id' => $operationId, 'handoff_id' => $operationId,
            'state' => 'handoff_'.$status, 'status' => $status, 'handoff_status' => $status, 'teacher_informed' => $status === 'human_acknowledged'];
    }

    private function receipt(OperationRequest $request, string $actor, string $operationId): array
    {
        $stored = $this->outcomes->find($request->caller->service, $operationId);
        $result = ((array) ($stored?->body['data'] ?? []))['result'] ?? null;
        if ($stored?->authorizationBinding !== $this->binding($request, $actor) || ! is_array($result)
            || ! isset($result['session_id']) || ($request->payload['session_id'] ?? $result['session_id']) !== $result['session_id']) {
            throw new WireException(ErrorCode::NotFound);
        }

        return $result;
    }

    private function turns(AiSession $session): Builder
    {
        return AiTask::query()->where('ai_tasks.school_id', $session->school_id)->where('initiated_by', $session->student_id)
            ->where('agent_code', AgentCode::StudentTutorTurn->value)->where('external_session_id', $session->id);
    }

    private function listTurns(OperationRequest $request, string $actor): array
    {
        $session = $this->session($request, $actor);
        $this->assertSelection($session, $request);
        $after = $request->payload['after_turn'] ?? -1;

        return ['state' => 'ready', 'session_id' => $session->id, 'selection_revision' => $this->selection($session),
            'turns' => $this->turns($session)->latest('created_at')->limit(100)->get()->map($this->turn(...))
                ->filter(static fn (array $turn): bool => $turn['turn_sequence'] > $after)->sortBy('turn_sequence')->values()->all(),
            'ai_availability' => 'available'];
    }

    private function turnStatus(OperationRequest $request, string $actor): array
    {
        $session = $this->session($request, $actor);
        $target = $request->payload['target_operation_id'];
        $admission = RunRequestAdmission::query()->where('caller_service', $request->caller->service)
            ->where('operation_id', $target)->where('authorization_binding', 'ai.run.request:'.$request->caller->service.':'.$actor)->first();
        $task = $admission === null ? null : $this->turns($session)->where('operation_id', $admission->run_operation_id)->first();
        if ($task === null) {
            throw new WireException(ErrorCode::NotFound);
        }

        return [...$this->turn($task), 'operation_id' => $target, 'session_id' => $session->id,
            'state' => $task->status->value === 'completed' ? 'turn_completed' : 'turn_'.$task->status->value];
    }

    private function turn(AiTask $task): array
    {
        $input = AiTaskPayload::query()->where('ai_task_id', $task->id)->orderBy('created_at')->first(['input'])?->input;

        return ['task_id' => $task->id, 'turn_sequence' => (int) ($input['turn_sequence'] ?? 0), 'status' => $task->status->value];
    }

    private function continueTurns(OperationRequest $request, string $actor): array
    {
        $session = $this->session($request, $actor);
        $this->assertSelection($session, $request);
        $this->requireActive($session);
        $turn = $this->turns($session)->latest('created_at')->first();
        $next = $turn === null ? 1 : $this->turn($turn)['turn_sequence'] + 1;
        if ($request->payload['expected_turn_sequence'] !== $next) {
            throw new WireException(ErrorCode::StaleRevision);
        }

        return ['session_id' => $session->id, 'operation_id' => $request->operationId, 'resumed_at_turn' => $next,
            'writable' => true, 'state' => 'ready', 'selection_revision' => $this->selection($session)];
    }

    private function utterance(OperationRequest $request, string $actor): array
    {
        $session = $this->session($request, $actor);
        $this->requireActive($session);
        $serviceContext = $request->payload['service_context'];
        if (! in_array($serviceContext, ['school_lesson', 'home_homework'], true)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if (isset($session->voice_continuity['session'])) {
            throw new WireException(ErrorCode::Conflict);
        }
        $consent = app(ConsentService::class)->current($actor, 'voice_processing', ConsentScope::Platform, null);
        if (! $consent?->granted) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $input = $request->payload['utterance_payload'];
        if ($input['context_revision'] !== $session->learning_context_revision) {
            throw new WireException(ErrorCode::StaleRevision);
        }
        $driver = app(VoiceSessionPort::class)->open(new VoiceSessionRequest(
            $session->id, $actor, $session->kb_topic_id, $session->cnt_module_id, $serviceContext,
        ));
        $voice = app(CoordinateLiveVoiceContinuity::class);
        $voice->admitUtterance($session->school_id, $session->id, $actor, $driver->externalSessionId,
            $input['input_key'], $input['input_item_id'], $input['audio_hash'], $input['auth_revision'],
            $input['context_revision'], $consent->id);
        $receipt = $voice->finalizeUtterance($session->school_id, $session->id, $input['input_key'],
            $input['final_segments'], $input['auth_revision'], $input['context_revision']);

        return ['session_id' => $session->id, 'turn_id' => $receipt->turnId, 'utterance_id' => $receipt->utteranceId,
            'binding_key' => $receipt->bindingKey, 'closure_revision' => $receipt->closureRevision,
            ...($receipt->generationEpoch >= 1 ? ['generation_epoch' => $receipt->generationEpoch] : []),
            'state' => $receipt->status, 'heard_text' => null, 'heard_certainty' => 'unknown'];
    }

    private function playout(OperationRequest $request, string $actor): array
    {
        $session = $this->session($request, $actor);
        $event = $request->payload['playout_event'];
        $offset = $request->payload['offset_ms'] ?? null;
        if (array_key_exists('interrupted_at_ms', $event) && $event['interrupted_at_ms'] !== $offset) {
            throw new WireException(ErrorCode::Invalid);
        }
        $receipt = app(CoordinateLiveVoiceContinuity::class)->recordPortionOrInterrupt(
            $session->school_id, $session->id, $event['binding_key'], $event['receipt_key'], $event['kind'],
            $event['portions'], $offset, $event['generation_epoch'],
            $event['closure_revision'], $event['revision'], $event['auth_revision'] ?? 0, $session->learning_context_revision,
            $event['utterance_id'],
        );

        return ['session_id' => $session->id, 'acknowledged' => true, 'state' => $receipt->status,
            'playout_kind' => $event['kind'], 'offset_ms' => $receipt->interruptedAtMs,
            'heard_text' => null, 'heard_certainty' => 'unknown'];
    }

    private function revoke(OperationRequest $request, string $actor): array
    {
        $session = $this->session($request, $actor);
        $payload = $request->payload;
        $decision = app(CoordinateLiveVoiceContinuity::class)->revokeOrClose(
            $session->school_id, $session->id, $payload['target_key'], $payload['reason'],
            $payload['expected_revision'], 0, $session->learning_context_revision,
        );

        if (! $decision->revoked) {
            throw new WireException(ErrorCode::Conflict);
        }

        return ['session_id' => $session->id, 'revoked' => true, 'state' => 'voice_revoked'];
    }

    private function transcript(OperationRequest $request, string $actor): array
    {
        $session = $this->session($request, $actor);

        $segments = [];
        if (app(ConsentService::class)->current($actor, 'voice_processing', ConsentScope::Platform, null)?->granted === true) {
            $receipts = WireCommand::query()->where('caller_service', $request->caller->service)
                ->where('authorization_binding', $this->binding($request, $actor))
                ->where('response_body->data->result->session_id', $session->id)
                ->whereNotNull('response_body->data->result->playout_kind')
                ->where('retain_until', '>', now())
                ->latest('created_at')->limit(256)->pluck('response_body');
            foreach ($receipts->reverse() as $receipt) {
                $playout = json_decode($receipt, true, flags: JSON_THROW_ON_ERROR)['data']['result'];
                $segments[] = ['kind' => 'playout', 'playout_kind' => $playout['playout_kind'],
                    'offset_ms' => $playout['offset_ms'], 'text' => null];
            }
        }

        // Playout receipts attest a client event, never what the learner heard.
        return ['session_id' => $session->id, 'state' => 'ready', 'segments' => $segments, 'heard_text' => null, 'heard_certainty' => 'unknown'];
    }

    private function requireActive(AiSession $session): void
    {
        if ($session->status !== AiSessionStatus::Active || $session->closure_operation_id !== null) {
            throw new WireException(ErrorCode::Conflict);
        }
    }

    private function assertSelection(AiSession $session, OperationRequest $request): void
    {
        $revision = $request->payload['selection_revision'] ?? null;
        if ($revision !== null && ! hash_equals($this->selection($session), $revision)) {
            throw new WireException(ErrorCode::StaleRevision);
        }
    }

    private function selection(AiSession $session): string
    {
        return hash('sha256', $session->id.':'.$session->learning_context_revision);
    }

    private function projection(AiSession $session): array
    {
        $active = $session->status === AiSessionStatus::Active && $session->closure_operation_id === null;

        return ['session_id' => $session->id, 'school_id' => $session->school_id, 'topic_id' => $session->kb_topic_id,
            'module_id' => $session->cnt_module_id, 'state' => $active ? 'ready' : 'session_closed',
            'selection_revision' => $this->selection($session), 'learning_context_revision' => $session->learning_context_revision,
            'learning_context' => $session->learning_context, 'educational_status' => $session->status->value,
            'closure_status' => $session->closure_state ?? 'none', 'writable' => $active];
    }
}

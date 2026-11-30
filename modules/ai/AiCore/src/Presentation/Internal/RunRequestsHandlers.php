<?php

declare(strict_types=1);

namespace AiCore\Presentation\Internal;

use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Application\Ports\Identity\ActorPrincipal;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use AiCore\Application\Run\ResolveSubjectScope;
use AiCore\Application\Run\RunDataAdmission;
use AiCore\Application\Run\RunRequestObservations;
use AiCore\Contracts\AgentRegistry;
use AiCore\Contracts\AgentRunHandle;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\RunRequestAdmission;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Deadline;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\InputFingerprint;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use WeakMap;

/** The runner owns committed admission/reservation/task phases. Only the final wire receipt runs under wire locks. */
final readonly class RunRequestsHandlers
{
    /** @var WeakMap<OperationRequest, array{observations: RunRequestObservations, actor: string, binding: string, run: AgentRunRequest, handle: ?AgentRunHandle}> */
    private WeakMap $prepared;

    public function __construct(
        private TenantContext $tenant,
        private ActorPrincipal $principals,
        private SchoolMembershipReader $memberships,
        private AgentRegistry $agents,
        private AgentRunner $runner,
        private IdempotencyRegistry $outcomes,
    ) {
        $this->prepared = new WeakMap;
    }

    public function authorize(OperationRequest $request): string
    {
        $key = RunScope::key($request);
        if ($key->type !== 'school' || $request->expectedRevision !== null) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $data = $request->payload['request'];
        if (($data['school_id'] ?? null) !== $key->id) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $deadline = RunRequestObservations::requestDeadline() ?? Deadline::fromIncomingHeader(
            request()->header(Deadline::HEADER), RunRequestObservations::SENSITIVE_BUDGET_MS,
        );
        $observations = new RunRequestObservations($deadline);
        $observations->requireBudget(Deadline::MIN_CALL_BUDGET_MS, 'identity.principal');
        $runId = $data['input']['run_id'] ?? null;
        if ($runId !== null && (! is_string($runId) || ! Str::isUuid($runId))) {
            throw new WireException(ErrorCode::Invalid);
        }
        $actor = $runId !== null
            ? $this->principals->accountIdForRun($request->actorCredential, $key->id, $runId, $request->operation->id)
            : $this->principals->accountId($request->actorCredential, $key->id, $request->operation->id);
        if (($data['initiated_by'] ?? $actor) !== $actor || ($data['credit_account_id'] ?? null) !== null) {
            throw new WireException(ErrorCode::Forbidden);
        }
        foreach (['subject_id', 'student_id', 'external_session_id'] as $field) {
            if (isset($data[$field]) && ! Str::isUuid($data[$field])) {
                throw new WireException(ErrorCode::Invalid);
            }
        }
        $code = $data['agent_code'];
        if (! in_array($code, array_map(static fn ($agent) => $agent->code, $this->agents->all()), true)
            || (isset($data['estimate']) && (! preg_match('/^\d{1,10}(?:\.\d{1,4})?$/D', $data['estimate'])))
            || strlen(json_encode($data['input'], JSON_THROW_ON_ERROR)) > 65536) {
            throw new WireException(ErrorCode::Invalid);
        }
        $context = $data['service_context'] ?? 'school_lesson';
        $this->tenant->runFor($key, function () use ($actor, $key, $observations, $context): void {
            $membership = $observations->rememberMembership($key->id, $actor, fn () => $this->memberships->inSchool($actor, $key->id));
            if (! $membership->hasMembership() || ($context === 'home_homework' && ! ($membership->student || $membership->parent))
                || ($context === 'tutor_workspace' && ! ($membership->staffVerified && in_array('tutor', $membership->positions, true)))) {
                throw new WireException(ErrorCode::Forbidden);
            }
        });
        // Wire callers cannot set the charge. Leaving the estimate unset makes StartAgentRun use
        // the AI catalog; owner-computed estimates (such as media minutes) stay on native workflows.
        // The original wire body, including its estimate, still binds the idempotent admission.
        $input = $data['input'];
        unset($input['service_context']);
        if (isset($data['service_context'])) {
            $input['service_context'] = $context;
        }
        $run = new AgentRunRequest(
            agentCode: $code, schoolId: $key->id, input: $input,
            subjectType: $data['subject_type'] ?? null, subjectId: $data['subject_id'] ?? null,
            studentId: $data['student_id'] ?? null, initiatedBy: $actor,
            externalSessionId: $data['external_session_id'] ?? null,
        );
        $binding = 'ai.run.request:'.$request->caller->service.':'.$actor;
        $this->prepared[$request] = ['observations' => $observations, 'actor' => $actor, 'binding' => $binding, 'run' => $run, 'handle' => null];

        // The service provider binds authorize, prepare and revalidate. Observe a retained
        // receipt here so its current authority is available before the local transaction.
        $stored = WireKernel::initialOutcome($this->outcomes, $request);
        if ($stored !== null && $stored->authorizationBinding === $binding) {
            $hash = $request->fingerprint?->forStorage() ?? WireKernel::inputHash($request->operation, ['scope' => $request->scope,
                'payload' => $request->payload, 'expected_revision' => $request->expectedRevision]);
            if ($request->fingerprint?->matchesStored($stored->inputHash) ?? hash_equals($stored->inputHash, $hash)) {
                $this->observeReplay($request, $hash, $binding);
            }
        }

        return $binding;
    }

    /** Immutable local binding precedes remote IO, including unknown reserve outcomes and lost HTTP replies. */
    public function prepare(OperationRequest $request, string $hash, string $binding): void
    {
        $context = $this->prepared[$request] ?? throw new WireException(ErrorCode::Forbidden);
        $stored = $this->outcomes->find($request->caller->service, $request->operationId);
        if ($stored !== null) {
            $this->assertBinding($stored->inputHash, $stored->authorizationBinding, $hash, $binding, $request->fingerprint);
            $this->observeReplay($request, $hash, $binding);

            return;
        }
        $admission = DB::transaction(function () use ($request, $hash, $binding) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 6052))', [
                'ai.runs.request:'.$request->caller->service.':'.$request->operationId,
            ]);
            $query = DB::table((new RunRequestAdmission)->getTable())->where('caller_service', $request->caller->service)->where('operation_id', $request->operationId);
            $row = $query->first();
            if ($row === null) {
                DB::table((new RunRequestAdmission)->getTable())->insert([
                    'caller_service' => $request->caller->service, 'operation_id' => $request->operationId,
                    'input_hash' => $hash, 'authorization_binding' => $binding,
                    'run_operation_id' => (string) Str::uuid7(), 'created_at' => now(),
                ]);
                $row = $query->firstOrFail();
            }
            $this->assertBinding($row->input_hash, $row->authorization_binding, $hash, $binding, $request->fingerprint);

            return $row;
        });
        $run = $this->admittedRun($context['run'], $admission->run_operation_id);
        $this->tenant->runFor(RunScope::key($request), function () use ($request, $context, $run): void {
            try {
                // This also re-observes entitlement and consent before returning an existing operation's task.
                $handle = RunRequestObservations::runWith($context['observations'], fn () => $this->runner->run($run));
            } catch (ValidationException $error) {
                $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $run->schoolId)->where('operation_id', $run->operationId)->first();
                if ($intent !== null && ! in_array($intent->state, [AiRunIntent::REJECTED, 'released'], true)) {
                    throw new WireException(ErrorCode::Unavailable, outcome: Outcome::Unknown);
                }
                throw new WireException(isset($error->errors()['operation_id']) ? ErrorCode::IdempotencyConflict
                    : (isset($error->errors()['consent']) || isset($error->errors()['agent_code']) ? ErrorCode::Forbidden : ErrorCode::Invalid));
            } catch (CapabilityUnavailable) {
                throw new WireException(ErrorCode::Unavailable, outcome: Outcome::Unknown);
            }
            $this->prepared[$request] = [...$context, 'run' => $run, 'handle' => $handle];
        });
    }

    public function observeReplay(OperationRequest $request, string $hash, string $binding): void
    {
        $context = $this->prepared[$request] ?? throw new WireException(ErrorCode::Forbidden);
        if ($context['handle'] !== null) {
            return;
        }
        $admission = RunRequestAdmission::query()->where('caller_service', $request->caller->service)
            ->where('operation_id', $request->operationId)->first() ?? throw new WireException(ErrorCode::NotFound);
        $this->assertBinding($admission->input_hash, $admission->authorization_binding, $hash, $binding, $request->fingerprint);
        $run = $this->admittedRun($context['run'], $admission->run_operation_id);
        $handle = $this->tenant->runFor(RunScope::key($request), function () use ($run, $context): AgentRunHandle {
            $task = AiTask::query()->where('ai_tasks.school_id', $run->schoolId)->where('operation_id', $run->operationId)
                ->first() ?? throw new WireException(ErrorCode::NotFound);
            if (! hash_equals((string) $task->request_hash, $run->requestHash())) {
                throw new WireException(ErrorCode::IdempotencyConflict);
            }
            // Use the runner's read-side authorities directly. Erasure during a remote
            // observation must never turn a replay into a new reservation or task.
            OwnerAdmission::require('ai.application.run.startagentrun.run');
            $observations = $context['observations'];
            if (! $observations->rememberEntitlement($run->schoolId, $run->agentCode,
                fn () => app(EntitlementPort::class)->isAgentEnabled(schoolId: $run->schoolId, agentCode: $run->agentCode))) {
                throw new WireException(ErrorCode::Forbidden);
            }
            try {
                $scope = app(ResolveSubjectScope::class)->resolve($run, $this->agents->get(code: $run->agentCode));
                RunRequestObservations::runWith($observations, fn () => app(RunDataAdmission::class)->observe($scope->schoolId, $scope->studentId, $run->agentCode));
            } catch (ValidationException $error) {
                throw new WireException(isset($error->errors()['consent']) ? ErrorCode::Forbidden : ErrorCode::Invalid);
            }

            return new AgentRunHandle(taskId: $task->id, status: $task->status->value, reused: true);
        });
        $this->prepared[$request] = [...$context, 'run' => $run, 'handle' => $handle];
    }

    private function admittedRun(AgentRunRequest $run, string $operationId): AgentRunRequest
    {
        return new AgentRunRequest($run->agentCode, $run->schoolId, $run->input, $run->subjectType, $run->subjectId,
            $run->studentId, $run->initiatedBy, externalSessionId: $run->externalSessionId,
            estimate: $run->estimate, operationId: $operationId);
    }

    public function revalidate(OperationRequest $request): string
    {
        $context = $this->prepared[$request] ?? throw new WireException(ErrorCode::Forbidden);
        $this->tenant->runFor(RunScope::key($request), function () use ($context): void {
            $run = $context['run'];
            // School read scope also includes platform rows; a school admission must lock only its own task.
            $task = AiTask::query()->where('ai_tasks.school_id', $run->schoolId)->where('operation_id', $run->operationId)->lockForUpdate()->first();
            if ($task === null || $task->id !== $context['handle']?->taskId || $task->initiated_by !== $context['actor']
                || ! hash_equals((string) $task->request_hash, $run->requestHash())) {
                throw new WireException(ErrorCode::Forbidden);
            }
        });

        return $context['binding'];
    }

    public function request(OperationRequest $request): HandlerResult
    {
        $context = $this->prepared[$request] ?? throw new WireException(ErrorCode::Forbidden);
        $handle = $context['handle'] ?? throw new WireException(ErrorCode::Unavailable, outcome: Outcome::Unknown);

        return new HandlerResult(['result' => ['task_id' => $handle->taskId, 'status' => $handle->status, 'reused' => $handle->reused]], status: 'pending');
    }

    private function assertBinding(string $storedHash, ?string $storedBinding, string $hash, string $binding, ?InputFingerprint $fingerprint = null): void
    {
        if ($storedBinding === null || ! hash_equals($storedBinding, $binding)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if (! ($fingerprint?->matchesStored($storedHash) ?? hash_equals($storedHash, $hash))) {
            throw new WireException(ErrorCode::IdempotencyConflict);
        }
    }
}

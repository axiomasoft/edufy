<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Ports\Commerce\CreditUnits;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Contracts\AgentRegistry;
use AiCore\Contracts\AgentRunHandle;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Agents\CrisisAgent;
use AiCore\Infrastructure\Agents\HomeworkCheckAgent;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class StartAgentRun implements AgentRunner
{
    private const ACTIVE_STATUSES = [
        AiTaskStatus::Queued,
        AiTaskStatus::Running,
        AiTaskStatus::AwaitingConfirmation,
        AiTaskStatus::Confirmed,
    ];

    public function __construct(
        private AgentRegistry|false|null $registry = null,
        private EntitlementPort|false|null $entitlements = null,
        private ResolveSubjectScope|false|null $scope = null,
        private StateMachinePort|false|null $machines = null,
        private HomeworkCheckAgent|false|null $homeworkCheck = null,
        private CrisisAgent|false|null $crisis = null,
        private TenantContext|false|null $tenant = null,
        private RunIntentGate|false|null $intents = null,
        private QueueRunExecution|false|null $executions = null,
    ) {}

    public function run(AgentRunRequest $request): AgentRunHandle
    {
        RuntimeOwnerAdmission::requireFor('ai.application.run.startagentrun.run', 'ai');
        TenantKey::assertColumn(RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), $request->schoolId);
        $this->outsideLocalTransaction() || throw new LogicException('Durable run admission must run outside a local transaction.');
        if ($request->operationId !== null) {
            Str::isUuid($request->operationId) || throw ValidationException::withMessages(['operation_id' => ['Run operation must be a UUID.']]);
        }
        $requestHash = $request->operationId === null ? null : $request->requestHash();
        $definition = RuntimeOwnerAdmission::resolveCollaborator($this->registry, AgentRegistry::class)->get(code: $request->agentCode);

        $observations = RunRequestObservations::current();
        $loadEntitlement = fn (): bool => RuntimeOwnerAdmission::resolveCollaborator($this->entitlements, EntitlementPort::class)->isAgentEnabled(schoolId: $request->schoolId, agentCode: $request->agentCode);
        if (! ($observations?->rememberEntitlement($request->schoolId, $request->agentCode, $loadEntitlement) ?? $loadEntitlement())) {
            throw ValidationException::withMessages(['agent_code' => ['Агент отключён для школы.']]);
        }

        $scope = RuntimeOwnerAdmission::resolveCollaborator($this->scope, ResolveSubjectScope::class)->resolve(request: $request, definition: $definition);

        $consentRef = app(RunDataAdmission::class)->observe($scope->schoolId, $scope->studentId, $definition->code);

        $operationTask = $this->findOperationTask($request, $requestHash);
        if ($operationTask !== null) {
            return new AgentRunHandle(taskId: $operationTask->id, status: $operationTask->status->value, reused: true);
        }
        $existing = $this->findActiveTask(request: $request);
        if ($existing !== null) {
            if ($request->operationId !== null || $existing->operation_id !== null) {
                throw ValidationException::withMessages(['operation_id' => ['The active subject belongs to another run operation.']]);
            }

            return new AgentRunHandle(
                taskId: (string) $existing->id,
                status: $existing->status->value,
                reused: true,
            );
        }

        $agent = AiAgent::query()->where('code', $request->agentCode)->firstOrFail();
        $rawEstimate = $request->estimate ?? (string) $agent->credit_price;
        if (! is_numeric($rawEstimate)) {
            throw new LogicException('Оценка прогона должна быть числом.');
        }
        $estimate = $rawEstimate;
        $intentGate = RuntimeOwnerAdmission::resolveCollaborator($this->intents, RunIntentGate::class);
        $observations?->requireBudget(RunRequestObservations::RESERVE_MIN_REMAINING_MS, 'commerce.reserve');
        $realProvider = in_array(config('aicore.llm.driver'), ['openai', 'anthropic', 'gemini', 'agenthub'], true);
        $intent = $realProvider
            ? app(ReserveRunIntent::class)->admitMetered($request, $this->buildPrompt($request->input, $definition->code), $scope->studentId, $consentRef)
            : $intentGate->admit(schoolId: $request->schoolId, agentCode: $definition->code, estimate: $estimate,
                operationId: $request->operationId, requestHash: $request->requestHash(), consentRef: $consentRef);
        // The reserved intent is the authority for money after an admission retry.
        $estimate = $intent === null ? $estimate : bcdiv((string) $intent->amount_minor, (string) CreditUnits::SCALE, 4);

        try {
            $taskId = DB::transaction(function () use ($request, $definition, $scope, $agent, $estimate, $intent, $intentGate, $requestHash): string {
                $creditsCost = bccomp($estimate, '0', 4) > 0 ? $estimate : '0';
                $creditAccountId = null;

                $taskId = RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->create(
                    edge: 'task.create',
                    subjectType: 'ai_task',
                    payload: [
                        'agent_id' => $agent->id,
                        'agent_code' => $definition->code,
                        'school_id' => $scope->schoolId,
                        'student_id' => $scope->studentId,
                        'subject_type' => $scope->subjectType,
                        'subject_id' => $scope->subjectId,
                        'confirm_required' => $definition->confirmRequired,
                        'estimate' => $estimate,
                        'credits_cost' => $creditsCost,
                        'credit_account_id' => $creditAccountId,
                        'reservation_id' => $intent?->reservation_id,
                        'contour' => $definition->contour->value,
                        'initiated_by' => $request->initiatedBy,
                        'external_session_id' => $request->externalSessionId,
                        'operation_id' => $request->operationId,
                        'request_hash' => $requestHash,
                        'input' => $request->input,
                    ],
                    actorId: $request->initiatedBy,
                );
                if ($intent !== null) {
                    $intentGate->link(intent: $intent, taskId: $taskId);
                }
                RuntimeOwnerAdmission::resolveCollaborator($this->executions, QueueRunExecution::class)->execute(
                    schoolId: $request->schoolId, taskId: $taskId,
                    prompt: $this->buildPrompt(input: $request->input, agentCode: $definition->code),
                    agentCode: $definition->code,
                );

                return $taskId;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent same-operation caller may have committed task + execution + intent link first.
            $winner = $this->findOperationTask($request, $requestHash);
            if ($winner !== null) {
                return new AgentRunHandle(taskId: $winner->id, status: $winner->status->value, reused: true);
            }
            throw $exception;
        }

        $task = AiTask::query()->whereKey($taskId)->firstOrFail();

        return new AgentRunHandle(taskId: $taskId, status: $task->status->value);
    }

    /** Harness wrapper level lives in edufy.wire.transaction_baseline; without that binding the threshold stays 0. */
    private function outsideLocalTransaction(): bool
    {
        $threshold = 0;
        if (app()->bound('edufy.wire.transaction_baseline')) {
            $baseline = app('edufy.wire.transaction_baseline');
            $connection = DB::getDefaultConnection();
            if (is_array($baseline) && is_int($baseline[$connection] ?? null)) {
                $threshold = $baseline[$connection];
            }
        }

        return DB::transactionLevel() === $threshold;
    }

    /** @param array<string, mixed> $input */
    private function buildPrompt(array $input, string $agentCode): string
    {
        if ($agentCode === AgentCode::HomeworkCheck->value) {
            return RuntimeOwnerAdmission::resolveCollaborator($this->homeworkCheck, HomeworkCheckAgent::class)->buildPrompt(input: $input);
        }

        if ($agentCode === AgentCode::Crisis->value) {
            return RuntimeOwnerAdmission::resolveCollaborator($this->crisis, CrisisAgent::class)->buildPrompt(input: $input);
        }

        if (isset($input['prompt']) && is_string($input['prompt'])) {
            return $input['prompt'];
        }

        return json_encode($input, JSON_THROW_ON_ERROR);
    }

    private function findActiveTask(AgentRunRequest $request): ?AiTask
    {
        if ($request->subjectId === null || $request->subjectType === null) {
            return null;
        }

        RuntimeOwnerAdmission::requireFor('ai.application.run.startagentrun.findActiveTask', 'ai');

        return AiTask::query()
            ->where('agent_code', $request->agentCode)
            ->where('subject_type', $request->subjectType)
            ->where('subject_id', $request->subjectId)
            ->whereIn('status', array_map(static fn (AiTaskStatus $status): string => $status->value, self::ACTIVE_STATUSES))
            ->first();
    }

    private function findOperationTask(AgentRunRequest $request, ?string $requestHash): ?AiTask
    {
        if ($request->operationId === null) {
            return null;
        }
        $task = AiTask::query()->where('ai_tasks.school_id', $request->schoolId)->where('operation_id', $request->operationId)->first();
        if ($task !== null && ! hash_equals((string) $task->request_hash, (string) $requestHash)) {
            throw ValidationException::withMessages(['operation_id' => ['Run operation was reused with a different request.']]);
        }

        return $task;
    }
}

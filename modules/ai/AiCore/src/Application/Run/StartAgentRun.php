<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Contracts\AgentDefinition;
use AiCore\Contracts\AgentRegistry;
use AiCore\Contracts\AgentRunHandle;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Contracts\LlmPort;
use AiCore\Contracts\MeteringPort;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Agents\CrisisAgent;
use AiCore\Infrastructure\Agents\HomeworkCheckAgent;
use AiCore\Infrastructure\Lifecycle\ConsentRevocationHandler;
use AiCore\Application\Ports\Commerce\CreditReservations;
use AiCore\Application\Ports\Commerce\CreditGate;
use AiCore\Application\Ports\Commerce\CreditGateSubject;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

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
        private CreditReservations|false|null $reserveCredits = null,
        private CreditGate|false|null $creditGate = null,
        private StateMachinePort|false|null $machines = null,
        private LlmPort|false|null $llm = null,
        private MeteringPort|false|null $metering = null,
        private CompleteAgentRun|false|null $complete = null,
        private HomeworkCheckAgent|false|null $homeworkCheck = null,
        private CrisisAgent|false|null $crisis = null,
        private AiTaskRunWriter|false|null $writer = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function run(AgentRunRequest $request): AgentRunHandle
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.run.startagentrun.run');
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->assertSchool($request->schoolId);
        $definition = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \AiCore\Contracts\AgentRegistry::class)->get(code: $request->agentCode);

        if (! \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->entitlements, \AiCore\Application\Ports\Commerce\EntitlementPort::class)->isAgentEnabled(schoolId: $request->schoolId, agentCode: $request->agentCode)) {
            throw ValidationException::withMessages(['agent_code' => ['Агент отключён для школы.']]);
        }

        $scope = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->scope, \AiCore\Application\Run\ResolveSubjectScope::class)->resolve(request: $request, definition: $definition);

        if ($scope->studentId !== null && in_array($definition->code, ['lesson_summary', 'recommendations'], true)) {
            app(ConsentRevocationHandler::class)->assertProfileUpdatesAllowed(
                studentId: $scope->studentId, schoolId: $scope->schoolId);
        }

        $existing = $this->findActiveTask(request: $request);
        if ($existing !== null) {
            return new AgentRunHandle(
                taskId: (string) $existing->id,
                status: $existing->status->value,
                reused: true,
            );
        }

        $agent = AiAgent::query()->where('code', $request->agentCode)->firstOrFail();
        $rawEstimate = $request->estimate ?? number_format((float) $agent->credit_price, 4, '.', '');
        if (! is_numeric($rawEstimate)) {
            throw new LogicException('Оценка прогона должна быть числом.');
        }
        $estimate = $rawEstimate;
        $subject = new CreditGateSubject(
            schoolId: $request->schoolId,
            userId: $request->studentId,
        );

        try {
            $taskId = DB::transaction(function () use ($request, $definition, $scope, $agent, $estimate, $subject): string {
                $gate = $request->estimate === null
                    ? \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->reserveCredits, CreditReservations::class)->reserve(
                        subject: $subject,
                        agentCode: $definition->code,
                        estimate: $estimate,
                    )
                    : \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->creditGate, \AiCore\Application\Ports\Commerce\CreditGate::class)->reserve(
                        subject: $subject,
                        agentCode: $definition->code,
                        estimate: $estimate,
                    );

                if ($gate->isDenied()) {
                    throw ValidationException::withMessages([
                        'credits' => [$this->denialMessage(reason: $gate->reason ?? 'insufficient_credits')],
                    ]);
                }

                $creditsCost = bccomp($estimate, '0', 4) > 0 ? $estimate : '0';
                $creditAccountId = $gate->accountId;

                return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->create(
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
                        'contour' => $definition->contour->value,
                        'initiated_by' => $request->initiatedBy,
                        'external_session_id' => $request->externalSessionId,
                        'input' => $request->input,
                    ],
                    actorId: $request->initiatedBy,
                );
            });
        } catch (ValidationException $exception) {
            throw $exception;
        }

        try {
            $this->dispatchLlm(taskId: $taskId, request: $request, definition: $definition);
        } catch (LogicException $exception) {
            if (AiTask::query()->whereKey($taskId)->where('status', AiTaskStatus::Running->value)->exists()) {
                \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
                    edge: 'task.fail',
                    subjectType: 'ai_task',
                    subjectId: $taskId,
                    actorId: $request->initiatedBy,
                    payload: ['error' => $exception->getMessage()],
                );
            }

            throw $exception;
        }

        $task = AiTask::query()->whereKey($taskId)->firstOrFail();

        return new AgentRunHandle(taskId: $taskId, status: $task->status->value);
    }

    private function denialMessage(string $reason): string
    {
        return match ($reason) {
            'no_account' => 'Для запуска прогона не найден платящий счёт.',
            'overdue_invoice' => 'Новые AI-прогоны заблокированы из-за просроченного инвойса.',
            default => 'Недостаточно кредитов для запуска прогона.',
        };
    }

    private function dispatchLlm(string $taskId, AgentRunRequest $request, AgentDefinition $definition): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.run.startagentrun.dispatchLlm');
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
            edge: 'task.start',
            subjectType: 'ai_task',
            subjectId: $taskId,
            actorId: $request->initiatedBy,
        );

        $prompt = $this->buildPrompt(input: $request->input, agentCode: $definition->code);
        $result = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->llm, \AiCore\Contracts\LlmPort::class)->complete(prompt: $prompt, options: ['agent_code' => $definition->code]);
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->metering, \AiCore\Contracts\MeteringPort::class)->record(taskId: $taskId, result: $result);
        $decoded = json_decode($result->text, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new LogicException('LLM output must decode to an array.');
        }
        /** @var array<string, mixed> $output */
        $output = $decoded;

        if ($definition->confirmRequired) {
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
                edge: 'task.await_confirmation',
                subjectType: 'ai_task',
                subjectId: $taskId,
                actorId: $request->initiatedBy,
                payload: ['output' => $output],
            );

            return;
        }

        DB::transaction(function () use ($taskId, $output, $request): void {
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->writer, \AiCore\Application\Run\AiTaskRunWriter::class)->writeOutput(taskId: $taskId, output: $output);
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->complete, \AiCore\Application\Run\CompleteAgentRun::class)->execute(taskId: $taskId, actorId: $request->initiatedBy);
        });
    }

    /** @param array<string, mixed> $input */
    private function buildPrompt(array $input, string $agentCode): string
    {
        if ($agentCode === AgentCode::HomeworkCheck->value) {
            return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->homeworkCheck, \AiCore\Infrastructure\Agents\HomeworkCheckAgent::class)->buildPrompt(input: $input);
        }

        if ($agentCode === AgentCode::Crisis->value) {
            return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->crisis, \AiCore\Infrastructure\Agents\CrisisAgent::class)->buildPrompt(input: $input);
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

        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.run.startagentrun.findActiveTask');
        return AiTask::query()
            ->where('agent_code', $request->agentCode)
            ->where('subject_type', $request->subjectType)
            ->where('subject_id', $request->subjectId)
            ->whereIn('status', array_map(static fn (AiTaskStatus $status): string => $status->value, self::ACTIVE_STATUSES))
            ->first();
    }
}

<?php

declare(strict_types=1);

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Application\Run\ExecuteRunExecution;
use AiCore\Contracts\AgentRunHandle;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiTask;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\CommerceEntitlements;
use AiCore\Tests\Support\ErasureRequests;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Str;

function seedAiTaskLifecycle(): void
{
    AiPolicy::forPlatform();
    CommerceEntitlements::bind();
    test()->seed(AiAgentsSeeder::class);
    app(EnsureTaskPartitions::class)->execute();
    config(['aicore.llm.driver' => 'fake']);
}

function aiLifecycleSchool(): SchoolRef
{
    return SchoolRef::create();
}

function aiInSchool(string $schoolId, callable $operation): mixed
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), $operation);
}

function aiRunRequest(
    string $schoolId,
    string $agentCode,
    ?string $subjectType = null,
    ?string $subjectId = null,
    ?string $initiatedBy = null,
    array $input = ['prompt' => 'probe lifecycle'],
): AgentRunRequest {
    return new AgentRunRequest(
        agentCode: $agentCode,
        schoolId: $schoolId,
        input: $input,
        subjectType: $subjectType,
        subjectId: $subjectId ?? ($subjectType !== null ? (string) Str::uuid7() : null),
        initiatedBy: $initiatedBy,
    );
}

function aiRunAgent(AgentRunRequest $request): AgentRunHandle
{
    return aiInSchool(schoolId: $request->schoolId, operation: function () use ($request): AgentRunHandle {
        if ($request->initiatedBy === null) {
            $request = new AgentRunRequest(
                agentCode: $request->agentCode,
                schoolId: $request->schoolId,
                input: $request->input,
                subjectType: $request->subjectType,
                subjectId: $request->subjectId,
                initiatedBy: UserRef::create()->id,
                creditAccountId: $request->creditAccountId,
                externalSessionId: $request->externalSessionId,
            );
        }

        return app(AgentRunner::class)->run(request: $request);
    });
}

function aiAgent(string $code): AiAgent
{
    return app(TenantContext::class)->runFor(TenantKey::platform(),
        fn (): AiAgent => AiAgent::query()->where('code', $code)->firstOrFail(),
    );
}

/** @param array<string, mixed> $attributes */
function aiRunDetector(callable $operation): mixed
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), operation: $operation);
}

function aiCreateTask(string $schoolId, array $attributes = []): AiTask
{
    $agentCode = is_string($attributes['agent_code'] ?? null)
        ? $attributes['agent_code']
        : AgentCode::HomeworkCheck->value;
    $agent = aiAgent(code: $agentCode);

    return aiInSchool(
        schoolId: $schoolId,
        operation: fn (): AiTask => AiTask::factory()->create([
            'agent_id' => $agent->id,
            'agent_code' => $agent->code,
            'school_id' => $schoolId,
            'confirm_required' => $agentCode === AgentCode::HomeworkCheck->value,
            ...$attributes,
        ]),
    );
}

/** Same seeded free-agent definitions; worker lifecycle tests supply answered owner facts explicitly. */
function seedAiDurableLifecycle(): void
{
    seedAiTaskLifecycle();
    InteractiveWorld::bind();
    ErasureRequests::bind();
}

/** Explicit worker step after admission committed; never invokes a provider from inside the request transaction. */
function aiExecuteQueuedRun(string $schoolId, AgentRunHandle $handle): AgentRunHandle
{
    return aiInSchool($schoolId, function () use ($schoolId, $handle): AgentRunHandle {
        expect($handle->status)->toBe(AiTaskStatus::Queued->value);
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->where('task_id', $handle->taskId)->firstOrFail();
        expect($execution->state)->toBe(AiRunExecution::QUEUED);
        app(ExecuteRunExecution::class)->execute($schoolId, $execution->id);
        $task = AiTask::query()->findOrFail($handle->taskId);

        return new AgentRunHandle(taskId: $handle->taskId, status: $task->status->value, reused: $handle->reused);
    });
}

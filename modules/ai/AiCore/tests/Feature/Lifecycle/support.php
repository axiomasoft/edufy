<?php

declare(strict_types=1);

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Contracts\AgentRunHandle;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Support\Str;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;

function seedAiTaskLifecycle(): void
{
    test()->seed(SetScopeLevelsSeeder::class);
    test()->seed(SetDefinitionsSeeder::class);
    test()->seed(SchoolOrgScopeLevelsSeeder::class);
    test()->seed(AiAgentsSeeder::class);
    app(EnsureTaskPartitions::class)->execute();
    config(['aicore.llm.driver' => 'fake']);
}

function aiLifecycleSchool(): School
{
    return School::factory()->create();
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
                initiatedBy: User::factory()->create()->id,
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

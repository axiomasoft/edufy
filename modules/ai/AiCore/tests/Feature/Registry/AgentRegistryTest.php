<?php

declare(strict_types=1);

use AiCore\Contracts\AgentDefinition;
use AiCore\Contracts\AgentRegistry;
use AiCore\Contracts\Enums\AgentAutonomy;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Models\AiAgent;
use AiCore\Infrastructure\Registry\AgentDefinitions;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use Database\Seeders\SetDefinitionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use AiCore\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\AuditLog;
use SchoolOrg\Database\Seeders\SchoolOrgScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    $this->seed(SchoolOrgScopeLevelsSeeder::class);
});

it('registers fourteen canonical agents at bootstrap', function (): void {
    expect(app(AgentRegistry::class)->all())->toHaveCount(14);
});

it('seeds ai_agents idempotently from the registry', function (): void {
    $this->seed(AiAgentsSeeder::class);
    $firstSnapshot = AiAgent::query()->orderBy('code')->get(['code', 'name', 'autonomy', 'default_enabled', 'credit_price', 'is_active'])->toArray();

    $this->seed(AiAgentsSeeder::class);

    expect(AiAgent::query()->count())->toBe(14)
        ->and(AiAgent::query()->orderBy('code')->get(['code', 'name', 'autonomy', 'default_enabled', 'credit_price', 'is_active'])->toArray())
        ->toBe($firstSnapshot);
});

it('rejects weakening a hard-floor agent autonomy at school scope', function (): void {
    $school = School::factory()->create();
    $settings = app(SettingsPort::class);

    app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($settings, $school): void {
        expect(fn () => $settings->put(
            key: 'ai.agent_autonomy.homework_check',
            level: 'school',
            scopeId: $school->id,
            value: 'auto',
        ))->toThrow(ValidationException::class);
    });
});

it('allows tightening a configurable agent autonomy at school scope', function (): void {
    $school = School::factory()->create();
    $registry = app(AgentRegistry::class);
    $settings = app(SettingsPort::class);

    app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($settings, $school, $registry): void {
        $settings->put(
            key: 'ai.agent_autonomy.lesson_summary',
            level: 'school',
            scopeId: $school->id,
            value: 'confirm',
        );

        expect($registry->effectiveAutonomy(code: AgentCode::LessonSummary->value, schoolId: $school->id))
            ->toBe(AgentAutonomy::Confirm);
    });
});

it('resolves effective autonomy only through settings', function (): void {
    $school = School::factory()->create();
    $registry = app(AgentRegistry::class);

    app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($registry, $school): void {
        expect($registry->effectiveAutonomy(code: AgentCode::SchoolCopilot->value, schoolId: $school->id))
            ->toBe(AgentAutonomy::Assist);
    });
});

it('answers entitlement through default_enabled and is_active with an audit record', function (): void {
    $school = School::factory()->create();
    $this->seed(AiAgentsSeeder::class);

    $enabled = app(TenantContext::class)->runForSchool(
        schoolId: $school->id,
        operation: fn (): bool => app(EntitlementPort::class)->isAgentEnabled(
            schoolId: $school->id,
            agentCode: AgentCode::Recommendations->value,
        ),
    );

    $hasAudit = app(TenantContext::class)->runForSchool(
        schoolId: $school->id,
        operation: fn (): bool => AuditLog::query()->where('action', 'billing.entitlement.agent_unchecked')->exists(),
    );

    expect($enabled)->toBeFalse()
        ->and($hasAudit)->toBeTrue();
});

it('rejects agent registration when capability slug is missing from api catalog', function (): void {
    $registry = app(AgentRegistry::class);
    $definitions = AgentDefinitions::definitions();
    $first = $definitions[0];

    expect(fn () => $registry->register(definition: new AgentDefinition(
        code: 'probe_agent',
        autonomyFloor: $first->autonomyFloor,
        confirmRequired: $first->confirmRequired,
        sideEffect: $first->sideEffect,
        capabilitySlug: 'api.missing.capability',
        entitlementSlug: 'probe_agent',
        contour: $first->contour,
        subjectTypes: [],
        hardFloor: false,
        name: 'Probe',
        description: 'Probe',
        defaultEnabled: false,
    )))->toThrow(LogicException::class, 'не зарегистрирован в каталоге api');
});

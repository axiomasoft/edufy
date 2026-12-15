<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Contracts\AgentDefinition;
use AiCore\Contracts\AgentRegistry;
use AiCore\Contracts\Enums\AgentAutonomy;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Models\AiAgent;
use AiCore\Infrastructure\Registry\AgentDefinitions;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    AiPolicy::forPlatform();
});

it('registers every canonical agent at bootstrap', function (): void {
    expect(collect(app(AgentRegistry::class)->all())->pluck('code')->all())
        ->toEqualCanonicalizing(array_column(AgentCode::cases(), 'value'));
});

it('seeds ai_agents idempotently from the registry', function (): void {
    /** @var ServiceTestCase $this */
    $this->seed(AiAgentsSeeder::class);
    $firstSnapshot = AiAgent::query()->orderBy('code')->get(['code', 'name', 'autonomy', 'default_enabled', 'credit_price', 'is_active'])->toArray();

    $this->seed(AiAgentsSeeder::class);

    expect(AiAgent::query()->count())->toBe(count(AgentCode::cases()))
        ->and(AiAgent::query()->orderBy('code')->get(['code', 'name', 'autonomy', 'default_enabled', 'credit_price', 'is_active'])->toArray())
        ->toBe($firstSnapshot);
});

it('rejects weakening a hard-floor agent autonomy at school scope', function (string $agentCode): void {
    $school = SchoolRef::create();
    $settings = app(SettingsPort::class);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($settings, $school, $agentCode): void {
        $settings->put(key: 'ai.agent_autonomy.'.$agentCode, level: 'school', scopeId: $school->id, value: 'auto');
        expect(fn () => app(AgentRegistry::class)->effectiveAutonomy(code: $agentCode, schoolId: $school->id))
            ->toThrow(ValidationException::class);
    });
})->with(['homework_check', 'report_dictation']);

it('allows tightening a configurable agent autonomy at school scope', function (): void {
    $school = SchoolRef::create();
    $registry = app(AgentRegistry::class);
    $settings = app(SettingsPort::class);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($settings, $school, $registry): void {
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
    $school = SchoolRef::create();
    $registry = app(AgentRegistry::class);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($registry, $school): void {
        expect($registry->effectiveAutonomy(code: AgentCode::SchoolCopilot->value, schoolId: $school->id))
            ->toBe(AgentAutonomy::Assist);
    });
});

it('does not grant entitlement from local defaults when Commerce is unconfigured', function (): void {
    $school = SchoolRef::create();
    /** @var ServiceTestCase $this */
    $this->seed(AiAgentsSeeder::class);
    AiAgent::query()->where('code', AgentCode::Recommendations->value)->update(['default_enabled' => true]);
    $url = getenv('AI_COMMERCE_URL');
    $credential = getenv('AI_COMMERCE_CREDENTIAL');
    putenv('AI_COMMERCE_URL');
    putenv('AI_COMMERCE_CREDENTIAL');
    try {
        expect(AiAgent::query()->where('code', AgentCode::Recommendations->value)->firstOrFail()->default_enabled)->toBeTrue();
        expect(fn () => app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn () => app(EntitlementPort::class)->isAgentEnabled($school->id, AgentCode::Recommendations->value)))
            ->toThrow(CapabilityUnavailable::class, 'wire_not_configured');
    } finally {
        $url === false ? putenv('AI_COMMERCE_URL') : putenv('AI_COMMERCE_URL='.$url);
        $credential === false ? putenv('AI_COMMERCE_CREDENTIAL') : putenv('AI_COMMERCE_CREDENTIAL='.$credential);
    }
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

// The policy fixture covers every ai.agent_autonomy.<agent> catalog key with its default (S5: an uncovered key in a
// test transaction is snapshot_stale_in_transaction, correct in production; V6 v63 report_dictation/school_copilot).
it('covers every ai.agent_autonomy key of the platform catalog with its default', function (): void {
    $dir = __DIR__;
    while (! is_file($dir.'/contracts/ai/platform/v1/settings.json') && $dir !== dirname($dir)) {
        $dir = dirname($dir);
    }
    $catalog = json_decode((string) file_get_contents($dir.'/contracts/ai/platform/v1/settings.json'), true, 512, JSON_THROW_ON_ERROR);
    $expected = [];
    foreach ($catalog['definitions'] as $entry) {
        if (str_starts_with($entry['key'], 'ai.agent_autonomy.')) {
            $expected[$entry['key']] = $entry['default_value'];
        }
    }
    expect($expected)->not->toBeEmpty();
    foreach ($expected as $key => $default) {
        expect(AiPolicy::DEFAULTS)->toHaveKey($key)
            ->and(AiPolicy::DEFAULTS[$key])->toBe($default);
    }
});

<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use ContentStudio\Application\Content\Providers\DispatchVidGenerationJob;
use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Contracts\ProviderDispatchDenyReason;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway;
use ContentStudio\Infrastructure\Providers\FakeTtsAdapter;
use ContentStudio\Infrastructure\Providers\FakeVideoGenAdapter;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;

require_once __DIR__.'/support/PipelineSupport.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()->instance(AuditPort::class, new class implements AuditPort
    {
        public function write(AuditRecord $record): AuditKey
        {
            return new AuditKey(id: 1, createdAt: new DateTimeImmutable);
        }

        public function sensitiveRead(AuditRecord $record, callable $read): mixed
        {
            return $read();
        }

        public function find(AuditKey $key): ?AuditRecord
        {
            return null;
        }
    });

    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SchoolOrgScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    $this->tenant = app(TenantContext::class);
    $this->school = School::factory()->create();
    $this->module = CntModule::factory()->create();
    $this->aiTask = $this->tenant->runFor(TenantKey::platform(), fn () => AiTask::factory()->create());
});

afterEach(function (): void {
    $this->tenant->clear();
});

function contentScopeIds(School $school): array
{
    return ['school' => $school->id];
}

function sampleGenerationRequest(CntModule $module): GenerationRequest
{
    return new GenerationRequest(
        moduleId: $module->id,
        sceneId: null,
        promptPayload: ['kb_excerpt' => 'Дроби: определение и примеры.'],
    );
}

it('does not create a job for foreign video provider when cross-border generation is disabled', function (): void {
    $this->tenant->runFor(new TenantKey('school', $this->school->id), function (): void {
        app(SettingsPort::class)->put(
            key: 'content.default_video_provider',
            level: 'school',
            scopeId: $this->school->id,
            value: FakeVideoGenAdapter::ADAPTER_NAME,
        );

        $outcome = app(DispatchVidGenerationJob::class)->execute(
            jobType: VidJobType::VideoGen,
            moduleId: $this->module->id,
            sceneId: null,
            aiTaskId: $this->aiTask->id,
            request: sampleGenerationRequest(module: $this->module),
            scopeIds: contentScopeIds(school: $this->school),
        );

        expect($outcome->dispatched)->toBeFalse()
            ->and($outcome->denyReason)->toBe(ProviderDispatchDenyReason::CrossBorderBlocked)
            ->and(VidGenerationJob::query()->count())->toBe(0);
    });
});

it('creates a job for foreign video provider when cross-border generation is enabled by the school', function (): void {
    $this->tenant->runFor(new TenantKey('school', $this->school->id), function (): void {
        app(SettingsPort::class)->put(
            key: 'content.default_video_provider',
            level: 'school',
            scopeId: $this->school->id,
            value: FakeVideoGenAdapter::ADAPTER_NAME,
        );
        app(SettingsPort::class)->put(
            key: 'content.allow_cross_border_generation',
            level: 'school',
            scopeId: $this->school->id,
            value: true,
        );

        $outcome = app(DispatchVidGenerationJob::class)->execute(
            jobType: VidJobType::VideoGen,
            moduleId: $this->module->id,
            sceneId: null,
            aiTaskId: $this->aiTask->id,
            request: sampleGenerationRequest(module: $this->module),
            scopeIds: contentScopeIds(school: $this->school),
        );

        expect($outcome->dispatched)->toBeTrue()
            ->and($outcome->job?->providerAdapter)->toBe(FakeVideoGenAdapter::ADAPTER_NAME);
    });
});

it('creates a job for ru tts provider regardless of cross-border setting', function (): void {
    $this->tenant->runFor(new TenantKey('school', $this->school->id), function (): void {
        app(SettingsPort::class)->put(
            key: 'content.default_tts_provider',
            level: 'school',
            scopeId: $this->school->id,
            value: FakeTtsAdapter::ADAPTER_NAME_RU,
        );

        $outcome = app(DispatchVidGenerationJob::class)->execute(
            jobType: VidJobType::Tts,
            moduleId: $this->module->id,
            sceneId: null,
            aiTaskId: $this->aiTask->id,
            request: sampleGenerationRequest(module: $this->module),
            scopeIds: contentScopeIds(school: $this->school),
        );

        expect($outcome->dispatched)->toBeTrue()
            ->and($outcome->job?->providerAdapter)->toBe(FakeTtsAdapter::ADAPTER_NAME_RU);
    });
});

it('returns configuration refusal when default provider key is empty', function (): void {
    $this->tenant->runFor(new TenantKey('school', $this->school->id), function (): void {
        $outcome = app(DispatchVidGenerationJob::class)->execute(
            jobType: VidJobType::VideoGen,
            moduleId: $this->module->id,
            sceneId: null,
            aiTaskId: $this->aiTask->id,
            request: sampleGenerationRequest(module: $this->module),
            scopeIds: contentScopeIds(school: $this->school),
        );

        expect($outcome->dispatched)->toBeFalse()
            ->and($outcome->denyReason)->toBe(ProviderDispatchDenyReason::ProviderNotConfigured)
            ->and(VidGenerationJob::query()->count())->toBe(0);
    });
});

it('defaults content.allow_cross_border_generation to false', function (): void {
    $this->tenant->runFor(new TenantKey('school', $this->school->id), function (): void {
        expect((bool) app(SettingsPort::class)->resolve(
            key: 'content.allow_cross_border_generation',
            scopeIds: contentScopeIds(school: $this->school),
        ))->toBeFalse();
    });
});

it('blocks foreign tts when cross-border generation is disabled', function (): void {
    $this->tenant->runFor(new TenantKey('school', $this->school->id), function (): void {
        app(SettingsPort::class)->put(
            key: 'content.default_tts_provider',
            level: 'school',
            scopeId: $this->school->id,
            value: FakeTtsAdapter::ADAPTER_NAME_FOREIGN,
        );

        $outcome = app(DispatchVidGenerationJob::class)->execute(
            jobType: VidJobType::Tts,
            moduleId: $this->module->id,
            sceneId: null,
            aiTaskId: $this->aiTask->id,
            request: sampleGenerationRequest(module: $this->module),
            scopeIds: contentScopeIds(school: $this->school),
        );

        expect($outcome->dispatched)->toBeFalse()
            ->and($outcome->denyReason)->toBe(ProviderDispatchDenyReason::CrossBorderBlocked);
    });
});

it('does not start AgentRunner when gateway dispatch is blocked by the cross-border gate', function (): void {
    seedContentPipeline();
    config(['aicore.llm.driver' => 'fake']);

    $this->tenant->runFor(new TenantKey('school', $this->school->id), function (): void {
        gateSchoolAccount(school: $this->school, balance: '500.0000');
        app(SettingsPort::class)->put(
            key: 'content.default_video_provider',
            level: 'school',
            scopeId: $this->school->id,
            value: FakeVideoGenAdapter::ADAPTER_NAME,
        );
        AiAgent::query()->where('code', 'content_video_gen')->update(['credit_price' => 25]);

        $tasksBefore = AiTask::query()->count();

        $outcome = app(AgentRunnerGateway::class)->dispatchVidJob(
            jobType: VidJobType::VideoGen,
            moduleId: $this->module->id,
            sceneId: null,
            schoolId: $this->school->id,
            request: sampleGenerationRequest(module: $this->module),
            scopeIds: contentScopeIds(school: $this->school),
            actorId: null,
        );

        expect($outcome->dispatched)->toBeFalse()
            ->and($outcome->accepted())->toBeFalse()
            ->and($outcome->denyReason)->toBe(ProviderDispatchDenyReason::CrossBorderBlocked)
            ->and(VidGenerationJob::query()->count())->toBe(0)
            ->and(AiTask::query()->count())->toBe($tasksBefore);
    });
});

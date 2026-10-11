<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use Billing\Contracts\CreditEntryType;
use Billing\Domain\Models\CreditEntry;
use ContentStudio\Application\Content\Pipeline\DispatchGenerationJobs;
use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Infrastructure\Providers\FakeVideoGenAdapter;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Domain\Models\DomainEventOutbox;

require_once __DIR__.'/support/PipelineSupport.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    seedContentPipeline();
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
    $this->school = contentPipelineSchool();
    $this->module = contentPipelineModule(school: $this->school);
    contentPipelineConfigureProviders(school: $this->school);
    $this->account = gateSchoolAccount(school: $this->school, balance: '0.0100');
    AiAgent::query()->whereIn('code', [
        'content_video_gen',
        'content_tts_gen',
        'content_consistency_check',
        'content_assembly',
    ])->update(['credit_price' => 25]);
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('keeps the module storyboarded and emits content.production.blocked_by_credits when credits are insufficient', function (): void {
    $scope = contentPipelineScope(school: $this->school);

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($scope): void {
        contentPipelineRunScriptAndStoryboard(school: $this->school, module: $this->module);

        expect($this->module->fresh()->status)->toBe(ContentModuleStatus::Storyboarded);

        $result = app(DispatchGenerationJobs::class)->execute(
            moduleId: $this->module->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
        );

        expect($result)->toBeNull()
            ->and($this->module->fresh()->status)->toBe(ContentModuleStatus::Storyboarded)
            ->and(DomainEventOutbox::query()->where('name', 'studio.production.blocked_by_credits')->exists())->toBeTrue();
    });
});

it('does not consume credits or fire generate when a foreign provider is forbidden by the cross-border gate', function (): void {
    $scope = contentPipelineScope(school: $this->school);
    $this->account->forceFill(['balance' => '500.0000'])->save();

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($scope): void {
        app(SettingsPort::class)->put(
            key: 'content.allow_cross_border_generation',
            level: 'school',
            scopeId: $this->school->id,
            value: false,
        );
        app(SettingsPort::class)->put(
            key: 'content.default_video_provider',
            level: 'school',
            scopeId: $this->school->id,
            value: FakeVideoGenAdapter::ADAPTER_NAME,
        );

        contentPipelineRunScriptAndStoryboard(school: $this->school, module: $this->module);

        $result = app(DispatchGenerationJobs::class)->execute(
            moduleId: $this->module->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
        );

        expect($result)->toBeNull()
            ->and($this->module->fresh()->status)->toBe(ContentModuleStatus::Storyboarded)
            ->and(VidGenerationJob::query()->count())->toBe(0)
            ->and(AiTask::query()->whereIn('agent_code', ['content_video_gen', 'content_tts_gen'])->count())->toBe(0)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Consume->value)->count())->toBe(0)
            ->and((string) $this->account->fresh()->balance)->toBe('500.0000');
    });
});

it('does not consume credits or fire generate when the configured production adapter is missing', function (): void {
    $scope = contentPipelineScope(school: $this->school);
    $this->account->forceFill(['balance' => '500.0000'])->save();

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($scope): void {
        app(SettingsPort::class)->put(
            key: 'content.default_video_provider',
            level: 'school',
            scopeId: $this->school->id,
            value: 'kling',
        );

        contentPipelineRunScriptAndStoryboard(school: $this->school, module: $this->module);

        $result = app(DispatchGenerationJobs::class)->execute(
            moduleId: $this->module->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
        );

        expect($result)->toBeNull()
            ->and($this->module->fresh()->status)->toBe(ContentModuleStatus::Storyboarded)
            ->and(VidGenerationJob::query()->count())->toBe(0)
            ->and(AiTask::query()->whereIn('agent_code', ['content_video_gen', 'content_tts_gen'])->count())->toBe(0)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Consume->value)->count())->toBe(0)
            ->and((string) $this->account->fresh()->balance)->toBe('500.0000');
    });
});

it('consumes exactly video plus tts prices for an allowed fake provider and transitions the module', function (): void {
    $scope = contentPipelineScope(school: $this->school);
    $this->account->forceFill(['balance' => '500.0000'])->save();

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($scope): void {
        contentPipelineRunScriptAndStoryboard(school: $this->school, module: $this->module);

        $result = app(DispatchGenerationJobs::class)->execute(
            moduleId: $this->module->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
        );

        $consumes = CreditEntry::query()->where('entry_type', CreditEntryType::Consume->value)->get();

        $consumed = $consumes->reduce(
            callback: fn (string $total, CreditEntry $entry): string => bcadd($total, (string) $entry->delta, 4),
            initial: '0.0000',
        );

        expect($result)->not->toBeNull()
            ->and($this->module->fresh()->status)->toBe(ContentModuleStatus::Generating)
            ->and(VidGenerationJob::query()->count())->toBe(2)
            ->and(VidGenerationJob::query()->where('job_type', VidJobType::VideoGen->value)->count())->toBe(1)
            ->and(VidGenerationJob::query()->where('job_type', VidJobType::Tts->value)->count())->toBe(1)
            ->and($consumes)->toHaveCount(2)
            ->and($consumed)->toBe('-50.0000')
            ->and((string) $this->account->fresh()->balance)->toBe('450.0000');
    });
});

it('does not fire module.generate when the storyboard has no scenes', function (): void {
    $scope = contentPipelineScope(school: $this->school);
    $this->account->forceFill(['balance' => '500.0000'])->save();

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($scope): void {
        contentPipelineRunScriptAndStoryboard(school: $this->school, module: $this->module);
        VidScene::query()->delete();

        $result = app(DispatchGenerationJobs::class)->execute(
            moduleId: $this->module->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
        );

        expect($result)->toBeNull()
            ->and($this->module->fresh()->status)->toBe(ContentModuleStatus::Storyboarded)
            ->and(VidGenerationJob::query()->count())->toBe(0)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Consume->value)->count())->toBe(0);
    });
});

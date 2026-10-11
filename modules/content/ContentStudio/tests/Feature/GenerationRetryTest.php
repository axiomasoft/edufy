<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use Billing\Contracts\CreditEntryType;
use Billing\Domain\Models\CreditEntry;
use ContentStudio\Application\Content\Pipeline\ResolveStyleProfile;
use ContentStudio\Application\Content\Pipeline\RetryGenerationJob;
use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Domain\Content\Enums\VidJobStatus;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Infrastructure\Providers\FakeVideoGenAdapter;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\School;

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
    gateSchoolAccount(school: $this->school, balance: '500.0000');
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

function contentPipelineAiTask(School $school, string $agentCode = 'content_video_gen'): AiTask
{
    $agent = AiAgent::query()->where('code', $agentCode)->firstOrFail();

    return AiTask::factory()->create([
        'agent_id' => $agent->id,
        'agent_code' => $agent->code,
        'school_id' => $school->id,
    ]);
}

it('creates a new job row with attempt 2 and a new ai_task_id while the previous job becomes retrying', function (): void {
    $scope = contentPipelineScope(school: $this->school);

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($scope): void {
        contentPipelineRunScriptAndStoryboard(school: $this->school, module: $this->module);

        $firstTask = contentPipelineAiTask(school: $this->school);
        $job = VidGenerationJob::factory()->forModule(module: $this->module)->create([
            'attempt' => 1,
            'status' => VidJobStatus::Failed->value,
            'ai_task_id' => $firstTask->id,
        ]);

        $retry = app(RetryGenerationJob::class)->execute(
            jobId: $job->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
        );

        expect($retry->attempt)->toBe(2)
            ->and($retry->ai_task_id)->not->toBe($firstTask->id)
            ->and($job->fresh()->status)->toBe(VidJobStatus::Retrying)
            ->and($firstTask->fresh()->id)->toBe($firstTask->id);
    });
});

it('marks the job failed and emits content.job.failed when max attempts is exceeded', function (): void {
    $scope = contentPipelineScope(school: $this->school);

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($scope): void {
        app(SettingsPort::class)->put(key: 'content.max_job_attempts', level: 'school', scopeId: $this->school->id, value: 1);

        $task = contentPipelineAiTask(school: $this->school);
        $job = VidGenerationJob::factory()->forModule(module: $this->module)->create([
            'attempt' => 1,
            'status' => VidJobStatus::Failed->value,
            'ai_task_id' => $task->id,
        ]);

        app(RetryGenerationJob::class)->execute(jobId: $job->id, schoolId: $this->school->id, scopeIds: $scope);

        expect($job->fresh()->status)->toBe(VidJobStatus::Failed)
            ->and(DomainEventOutbox::query()->where('name', 'studio.job.failed')->exists())->toBeTrue();
    });
});

it('does not start a job when style profile is unavailable', function (): void {
    $scope = contentPipelineScope(school: $this->school);

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($scope): void {
        app()->instance(ResolveStyleProfile::class, new class extends ResolveStyleProfile
        {
            public function forModule(string $moduleId): ?string
            {
                return null;
            }
        });

        $task = contentPipelineAiTask(school: $this->school);
        $job = VidGenerationJob::factory()->forModule(module: $this->module)->create([
            'ai_task_id' => $task->id,
            'status' => VidJobStatus::Failed->value,
        ]);

        expect(fn () => app(RetryGenerationJob::class)->execute(jobId: $job->id, schoolId: $this->school->id, scopeIds: $scope))
            ->toThrow(LogicException::class, 'Style profile недоступен для модуля.');
    });
});

it('does not consume credits or open a new job when retry hits a forbidden foreign provider', function (): void {
    $scope = contentPipelineScope(school: $this->school);

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($scope): void {
        AiAgent::query()->where('code', 'content_video_gen')->update(['credit_price' => 25]);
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

        $task = contentPipelineAiTask(school: $this->school);
        $job = VidGenerationJob::factory()->forModule(module: $this->module)->create([
            'attempt' => 1,
            'status' => VidJobStatus::Failed->value,
            'ai_task_id' => $task->id,
            'provider_adapter' => FakeVideoGenAdapter::ADAPTER_NAME,
        ]);

        expect(fn () => app(RetryGenerationJob::class)->execute(
            jobId: $job->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
        ))->toThrow(LogicException::class, 'Трансграничная генерация отключена');

        expect($job->fresh()->status)->toBe(VidJobStatus::Failed)
            ->and(VidGenerationJob::query()->count())->toBe(1)
            ->and(CreditEntry::query()->where('entry_type', CreditEntryType::Consume->value)->count())->toBe(0);
    });
});

it('consumes exactly one video price on an allowed fake retry and keeps consume idempotent for the new task', function (): void {
    $scope = contentPipelineScope(school: $this->school);

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($scope): void {
        AiAgent::query()->where('code', 'content_video_gen')->update(['credit_price' => 25]);

        contentPipelineRunScriptAndStoryboard(school: $this->school, module: $this->module);

        $task = contentPipelineAiTask(school: $this->school);
        $job = VidGenerationJob::factory()->forModule(module: $this->module)->create([
            'attempt' => 1,
            'status' => VidJobStatus::Failed->value,
            'ai_task_id' => $task->id,
            'provider_adapter' => FakeVideoGenAdapter::ADAPTER_NAME,
        ]);

        $retry = app(RetryGenerationJob::class)->execute(
            jobId: $job->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
        );

        $consumes = CreditEntry::query()->where('entry_type', CreditEntryType::Consume->value)->get();
        $consumed = $consumes->reduce(
            callback: fn (string $total, CreditEntry $entry): string => bcadd($total, (string) $entry->delta, 4),
            initial: '0.0000',
        );

        expect($retry->attempt)->toBe(2)
            ->and($retry->ai_task_id)->not->toBe($task->id)
            ->and($job->fresh()->status)->toBe(VidJobStatus::Retrying)
            ->and($consumes)->toHaveCount(1)
            ->and($consumed)->toBe('-25.0000')
            ->and(AiTask::query()->whereKey($retry->ai_task_id)->value('credit_entry_id'))->not->toBeNull();
    });
});

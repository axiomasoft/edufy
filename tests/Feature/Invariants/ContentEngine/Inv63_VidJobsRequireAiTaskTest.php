<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Enums\VidJobStatus;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Infrastructure\Detectors\VidJobsWithoutAiTaskDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('ContentEngineInvariants');

beforeEach(function (): void {
    seedContentPipeline();
    $this->school = contentPipelineSchool();
    $this->module = contentPipelineModule(school: $this->school);
    contentPipelineConfigureProviders(school: $this->school);
    gateSchoolAccount(school: $this->school, balance: '500.0000');
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('ContentEngineInvariants inv 63', function (): void {
    it('creates generation jobs with ai_task_id through the pipeline gateway', function (): void {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
            contentInvariantWalkToQaPending(school: $this->school, module: $this->module);
        });

        expect(contentRunDetector(fn () => app(VidJobsWithoutAiTaskDetector::class)->violationCount()))->toBe(0)
            ->and(VidGenerationJob::query()->where('module_id', $this->module->id)->whereNotNull('ai_task_id')->exists())->toBeTrue();
    });

    it('detector counts rows missing ai_task_id', function (): void {
        $moduleId = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => CntModule::factory()->create()->id);
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($moduleId): void {
            DB::statement('ALTER TABLE vid_generation_jobs DROP CONSTRAINT IF EXISTS vid_generation_jobs_ai_task_id_foreign');
            DB::statement('ALTER TABLE vid_generation_jobs ALTER COLUMN ai_task_id DROP NOT NULL');
            DB::table('vid_generation_jobs')->insert([
                'id' => (string) Str::uuid7(),
                'module_id' => $moduleId,
                'scene_id' => null,
                'job_type' => VidJobType::Tts->value,
                'provider_adapter' => 'probe',
                'status' => VidJobStatus::Queued->value,
                'attempt' => 1,
                'ai_task_id' => null,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        });

        expect(contentRunDetector(fn () => app(VidJobsWithoutAiTaskDetector::class)->violationCount()))->toBe(1);
    });

    it('negative ritual: inserting a job without ai_task_id violates NOT NULL', function (): void {
        $module = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => CntModule::factory()->create());
        $taskId = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): string => contentInvariantExistingAiTaskId());

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($module, $taskId): void {
            VidGenerationJob::factory()->create(['module_id' => $module->id, 'ai_task_id' => $taskId]);
            expect(fn () => DB::table('vid_generation_jobs')->insert([
                'id' => (string) Str::uuid7(),
                'module_id' => $module->id,
                'scene_id' => null,
                'job_type' => VidJobType::VideoGen->value,
                'provider_adapter' => 'probe',
                'status' => VidJobStatus::Queued->value,
                'attempt' => 1,
                'ai_task_id' => null,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]))->toThrow(QueryException::class);
        });
    });
});

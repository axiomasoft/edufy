<?php

declare(strict_types=1);

use ContentStudio\Application\Content\Pipeline\DispatchGenerationJobs;
use ContentStudio\Application\Content\Pipeline\ResolveStyleProfile;
use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Infrastructure\Detectors\VidJobsWithoutStyleProfileDetector;
use ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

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

describe('ContentEngineInvariants inv 65', function (): void {
    it('dispatches jobs only when the course style profile resolves', function (): void {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
            contentPipelineRunScriptAndStoryboard(school: $this->school, module: $this->module);
            app(DispatchGenerationJobs::class)->execute(moduleId: $this->module->id, schoolId: $this->school->id, scopeIds: contentPipelineScope(school: $this->school));
        });

        expect(contentRunDetector(fn () => app(VidJobsWithoutStyleProfileDetector::class)->violationCount()))->toBe(0);
    });

    it('detector counts video jobs on courses without style profile', function (): void {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            DB::statement('ALTER TABLE cnt_courses ALTER COLUMN style_profile_id DROP NOT NULL');
            $course = CntCourse::factory()->create(['style_profile_id' => null]);
            $module = CntModule::factory()->create(['course_id' => $course->id]);
            VidGenerationJob::factory()->create([
                'module_id' => $module->id,
                'job_type' => VidJobType::VideoGen->value,
                'ai_task_id' => contentInvariantExistingAiTaskId(),
            ]);
        });

        expect(contentRunDetector(fn () => app(VidJobsWithoutStyleProfileDetector::class)->violationCount()))->toBeGreaterThanOrEqual(1);
    });

    it('negative ritual: agent runner rejects dispatch without style profile', function (): void {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
            app()->instance(ResolveStyleProfile::class, new class extends ResolveStyleProfile
            {
                public function forModule(string $moduleId): ?string
                {
                    return null;
                }
            });

            expect(fn () => app(AgentRunnerGateway::class)->dispatchVidJob(
                jobType: VidJobType::VideoGen,
                moduleId: $this->module->id,
                sceneId: null,
                schoolId: $this->school->id,
                request: new GenerationRequest(moduleId: $this->module->id, sceneId: null, promptPayload: []),
                scopeIds: contentPipelineScope(school: $this->school),
                actorId: null,
            ))->toThrow(LogicException::class, 'Style profile недоступен для модуля.');
        });
    });
});

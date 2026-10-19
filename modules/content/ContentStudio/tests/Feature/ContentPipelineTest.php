<?php

declare(strict_types=1);

use AiCore\Application\Run\StartAgentRun;
use AiCore\Contracts\LlmPort;
use AiCore\Contracts\LlmResult;
use AiCore\Infrastructure\Llm\FakeLlmDriver;
use ContentStudio\Application\Content\Pipeline\AssembleModule;
use ContentStudio\Application\Content\Pipeline\DispatchGenerationJobs;
use ContentStudio\Application\Content\Pipeline\GenerateScript;
use ContentStudio\Application\Content\Pipeline\GenerateStoryboard;
use ContentStudio\Application\Content\Pipeline\RejectModule;
use ContentStudio\Application\Content\Pipeline\RestartModule;
use ContentStudio\Application\Content\Pipeline\RunConsistencyCheck;
use ContentStudio\Application\Content\Pipeline\SubmitForQa;
use ContentStudio\Application\Content\Publication\ArchiveModule;
use ContentStudio\Application\Ports\Ai\AgentRunner;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\VidJobStatus;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/support/PipelineSupport.php';
require_once __DIR__.'/support/PublicationSupport.php';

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
    $this->actor = contentPipelineActor();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('walks every legal module edge and blocks skipped-step shortcuts', function (): void {
    $module = $this->module;
    $scope = contentPipelineScope(school: $this->school);
    $actorId = $this->actor->id;

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($module, $scope, $actorId): void {
        app(GenerateScript::class)->execute(
            moduleId: $module->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
            actorId: $actorId,
        );
        expect($module->fresh()->status)->toBe(ContentModuleStatus::Scripted);

        app(GenerateStoryboard::class)->execute(moduleId: $module->id, actorId: $actorId);
        expect($module->fresh()->status)->toBe(ContentModuleStatus::Storyboarded);

        app(DispatchGenerationJobs::class)->execute(moduleId: $module->id, schoolId: $this->school->id, scopeIds: $scope);
        expect($module->fresh()->status)->toBe(ContentModuleStatus::Generating);

        contentPipelinePrepareAssemblyArtifact(moduleId: $module->id);
        app(RunConsistencyCheck::class)->execute(moduleId: $module->id, schoolId: $this->school->id, scopeIds: $scope);
        expect($module->fresh()->status)->toBe(ContentModuleStatus::ConsistencyChecked);

        app(AssembleModule::class)->execute(moduleId: $module->id, schoolId: $this->school->id, scopeIds: $scope);
        expect($module->fresh()->status)->toBe(ContentModuleStatus::Assembled);

        app(SubmitForQa::class)->execute(moduleId: $module->id);
        expect($module->fresh()->status)->toBe(ContentModuleStatus::QaPending);

        expect(fn () => app(StateMachinePort::class)->fire(
            edge: 'module.publish',
            subjectType: 'cnt_module',
            subjectId: $module->id,
        ))->toThrow(LogicException::class, 'Guard отклонил переход.');

        app(RejectModule::class)->execute(moduleId: $module->id);
        expect($module->fresh()->status)->toBe(ContentModuleStatus::Rejected);

        app(RestartModule::class)->execute(
            moduleId: $module->id,
            courseId: $module->course_id,
            scopeIds: $scope,
        );
        expect($module->fresh()->status)->toBe(ContentModuleStatus::Decomposed);
    });
});

it('persists script and storyboard from ai output with explicit actor approval', function (): void {
    $module = $this->module;
    $scope = contentPipelineScope(school: $this->school);
    $actorId = $this->actor->id;

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($module, $scope, $actorId): void {
        app(GenerateScript::class)->execute(
            moduleId: $module->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
            actorId: $actorId,
        );

        $script = CntScript::query()->where('module_id', $module->id)->firstOrFail();
        expect($script->visual_stream)->toStartWith('visual-from-ai:')
            ->and($script->audio_stream)->toStartWith('audio-from-ai:')
            ->and($script->status)->toBe('approved')
            ->and($script->approved_by)->toBe($actorId)
            ->and($script->ai_task_id)->not->toBeNull();

        app(GenerateStoryboard::class)->execute(moduleId: $module->id, actorId: $actorId);

        $scene = VidScene::query()->whereHas('storyboard', fn ($q) => $q->where('module_id', $module->id))->firstOrFail();
        expect($scene->description)->toStartWith('scene-from-ai:')
            ->and($scene->duration_seconds)->toBe(42);
    });
});

it('requires explicit actor for script generation', function (): void {
    $scope = contentPipelineScope(school: $this->school);

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($scope): void {
        expect(fn () => app(GenerateScript::class)->execute(
            moduleId: $this->module->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
        ))->toThrow(LogicException::class, 'actorId');
    });
});

it('does not advance module when consistency verdict fails', function (): void {
    $module = $this->module;
    $scope = contentPipelineScope(school: $this->school);
    $actorId = $this->actor->id;

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($module, $scope, $actorId): void {
        app(GenerateScript::class)->execute(
            moduleId: $module->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
            actorId: $actorId,
        );
        app(GenerateStoryboard::class)->execute(moduleId: $module->id, actorId: $actorId);
        app(DispatchGenerationJobs::class)->execute(moduleId: $module->id, schoolId: $this->school->id, scopeIds: $scope);

        $inner = app(FakeLlmDriver::class);
        app()->instance(LlmPort::class, new class($inner) implements LlmPort
        {
            public function __construct(private FakeLlmDriver $inner) {}

            public function complete(string $prompt, array $options = []): LlmResult
            {
                if (($options['agent_code'] ?? null) === 'content_consistency_check') {
                    return new LlmResult(
                        text: json_encode(['passed' => false, 'verdict' => 'mismatch'], JSON_THROW_ON_ERROR),
                        model: 'fake-llm',
                        tokensIn: 1,
                        tokensOut: 1,
                        latencyMs: 1,
                    );
                }

                return $this->inner->complete(prompt: $prompt, options: $options);
            }
        });
        foreach ([
            AgentRunner::class,
            StartAgentRun::class,
            AgentRunnerGateway::class,
            RunConsistencyCheck::class,
        ] as $abstract) {
            app()->forgetInstance($abstract);
        }

        $result = app(RunConsistencyCheck::class)->execute(
            moduleId: $module->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
        );

        expect($result)->toBeNull()
            ->and($module->fresh()->status)->toBe(ContentModuleStatus::Generating)
            ->and(VidGenerationJob::query()->where('job_type', VidJobType::ConsistencyCheck->value)->value('status'))
            ->toBe(VidJobStatus::Failed);
    });
});

it('does not assemble when storage artifact is missing', function (): void {
    $module = $this->module;
    $scope = contentPipelineScope(school: $this->school);
    $actorId = $this->actor->id;

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($module, $scope, $actorId): void {
        app(GenerateScript::class)->execute(
            moduleId: $module->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
            actorId: $actorId,
        );
        app(GenerateStoryboard::class)->execute(moduleId: $module->id, actorId: $actorId);
        app(DispatchGenerationJobs::class)->execute(moduleId: $module->id, schoolId: $this->school->id, scopeIds: $scope);
        app(RunConsistencyCheck::class)->execute(moduleId: $module->id, schoolId: $this->school->id, scopeIds: $scope);

        Storage::disk(config('filesystems.default'))->delete('assembled/'.$module->id);

        $result = app(AssembleModule::class)->execute(
            moduleId: $module->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
        );

        expect($result)->toBeNull()
            ->and($module->fresh()->status)->toBe(ContentModuleStatus::ConsistencyChecked)
            ->and(VidAsset::query()->where('module_id', $module->id)->count())->toBe(0);
    });
});

it('blocks direct status updates outside the content module state machine', function (): void {
    $module = $this->module;

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($module): void {
        expect(fn () => $module->update(['status' => ContentModuleStatus::Published->value]))
            ->toThrow(LogicException::class);

        expect(fn () => DB::table('cnt_modules')->where('id', $module->id)->update(['status' => ContentModuleStatus::Published->value]))
            ->toThrow(LogicException::class, 'Прямой UPDATE status вне именованного ребра запрещён.');
    });
});

it('rejects illegal shortcuts generating to published, storyboarded to assembled, and decomposed to qa_pending', function (): void {
    $module = $this->module;
    $actorId = $this->actor->id;

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function () use ($module, $actorId): void {
        $machine = app(StateMachinePort::class);
        $scope = contentPipelineScope(school: $this->school);

        app(GenerateScript::class)->execute(
            moduleId: $module->id,
            schoolId: $this->school->id,
            scopeIds: $scope,
            actorId: $actorId,
        );
        app(GenerateStoryboard::class)->execute(moduleId: $module->id, actorId: $actorId);
        app(DispatchGenerationJobs::class)->execute(moduleId: $module->id, schoolId: $this->school->id, scopeIds: $scope);

        expect(fn () => $machine->fire(edge: 'module.publish', subjectType: 'cnt_module', subjectId: $module->id))
            ->toThrow(LogicException::class);

        $fresh = CntModule::factory()->create([
            'course_id' => $module->course_id,
            'sequence' => 2,
            'status' => ContentModuleStatus::Storyboarded->value,
        ]);
        expect(fn () => $machine->fire(edge: 'module.assemble', subjectType: 'cnt_module', subjectId: $fresh->id))
            ->toThrow(LogicException::class);

        $decomposed = CntModule::factory()->create([
            'course_id' => $module->course_id,
            'sequence' => 3,
            'status' => ContentModuleStatus::Decomposed->value,
        ]);
        expect(fn () => $machine->fire(edge: 'module.submit_qa', subjectType: 'cnt_module', subjectId: $decomposed->id))
            ->toThrow(LogicException::class);
    });
});

it('archives a published module', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
        $published = publishedCntModuleFixture([
            'course_id' => $this->module->course_id,
            'sequence' => 2,
        ]);
        attachApprovedQaReview(module: $published);

        app(ArchiveModule::class)->execute(moduleId: $published->id);
        expect($published->fresh()->status)->toBe(ContentModuleStatus::Archived)
            ->and($published->fresh()->production_manifest)->not->toBeNull();
    });
});

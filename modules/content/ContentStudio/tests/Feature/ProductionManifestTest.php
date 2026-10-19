<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use ContentStudio\Application\Content\Classification\ClassifyModuleAge;
use ContentStudio\Application\Content\Manifest\BuildProductionManifest;
use ContentStudio\Application\Content\Manifest\ProductionLogView;
use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Enums\HumanContributionRole;
use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntQaReview;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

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
});

it('builds a manifest with every human contribution and model from production data', function (): void {
    $module = CntModule::factory()->create();
    $scriptApprover = User::factory()->create();
    $storyboardApprover = User::factory()->create();
    $qaReviewer = User::factory()->create();
    $classifier = User::factory()->create();

    $scriptOne = CntScript::factory()->create([
        'module_id' => $module->id,
        'version' => 1,
        'approved_by' => $scriptApprover->id,
    ]);
    CntScript::factory()->create([
        'module_id' => $module->id,
        'version' => 2,
        'approved_by' => $scriptApprover->id,
    ]);

    VidStoryboard::factory()->create([
        'module_id' => $module->id,
        'script_id' => $scriptOne->id,
        'approved_by' => $storyboardApprover->id,
    ]);

    $tasks = app(TenantContext::class)->runFor(TenantKey::platform(), function () {
        $agent = AiAgent::factory()->create();

        return collect([
            AiTask::factory()->create(['agent_id' => $agent->id, 'model' => 'kling-v1', 'agent_code' => 'content_video']),
            AiTask::factory()->create(['agent_id' => $agent->id, 'model' => 'eleven-v2', 'agent_code' => 'content_tts']),
            AiTask::factory()->create(['agent_id' => $agent->id, 'model' => 'kling-v2', 'agent_code' => 'content_video']),
        ]);
    });

    foreach ($tasks as $index => $task) {
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => AiTaskPayload::factory()->create([
            'ai_task_id' => $task->id,
            'input' => ['prompt' => "prompt-{$index}"],
        ]));

        VidGenerationJob::factory()->create([
            'module_id' => $module->id,
            'job_type' => $index === 1 ? VidJobType::Tts->value : VidJobType::VideoGen->value,
            'provider_adapter' => $index === 1 ? 'elevenlabs' : 'kling',
            'ai_task_id' => $task->id,
        ]);
    }

    CntQaReview::factory()->create([
        'module_id' => $module->id,
        'reviewed_by' => $qaReviewer->id,
        'verdict' => QaReviewVerdict::Approved->value,
        'reviewed_at' => now('UTC'),
    ]);

    app(ClassifyModuleAge::class)->execute(
        moduleId: $module->id,
        actorId: $classifier->id,
        rating: AgeRating::TwelvePlus,
        basis: 'Классификация для манифеста.',
    );

    $manifest = app(BuildProductionManifest::class)->forModule(moduleId: $module->id);

    expect($manifest->aiGenerated)->toBeTrue()
        ->and($manifest->models)->toHaveCount(3)
        ->and($manifest->aiTaskRefs)->toHaveCount(3)
        ->and($manifest->humanContributions)->toHaveCount(5);

    $roles = array_column($manifest->humanContributions, 'role');
    expect($roles)->toContain(HumanContributionRole::ScriptApprover->value)
        ->and($roles)->toContain(HumanContributionRole::StoryboardApprover->value)
        ->and($roles)->toContain(HumanContributionRole::QaReviewer->value)
        ->and($roles)->toContain(HumanContributionRole::AgeClassifier->value);
});

it('keeps manifest evidence after ai_tasks rows are removed', function (): void {
    $module = CntModule::factory()->create();
    $task = app(TenantContext::class)->runFor(TenantKey::platform(), function () {
        $agent = AiAgent::factory()->create();

        return AiTask::factory()->create(['agent_id' => $agent->id, 'model' => 'kling-v1', 'agent_code' => 'content_video']);
    });
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => AiTaskPayload::factory()->create([
        'ai_task_id' => $task->id,
        'input' => ['prompt' => 'retained-hash-source'],
    ]));

    VidGenerationJob::factory()->create([
        'module_id' => $module->id,
        'ai_task_id' => $task->id,
        'provider_adapter' => 'kling',
    ]);

    $manifest = app(BuildProductionManifest::class)->forModule(moduleId: $module->id);
    $expectedHash = $manifest->aiTaskRefs[0]['prompt_hash'];

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($module, $task): void {
        VidGenerationJob::query()->where('module_id', $module->id)->delete();
        // Simulate physical retention after the manifest snapshot. Production
        // task writes remain closed behind AiTaskWriteGuard named edges.
        $pdo = DB::connection()->getPdo();
        $payloadDelete = $pdo->prepare('DELETE FROM ai_task_payloads WHERE ai_task_id = ?');
        $payloadDelete->execute([$task->id]);
        $taskDelete = $pdo->prepare('DELETE FROM ai_tasks WHERE id = ?');
        $taskDelete->execute([$task->id]);
    });

    expect($manifest->models)->not->toBeEmpty()
        ->and($manifest->aiTaskRefs[0]['prompt_hash'])->toBe($expectedHash)
        ->and($manifest->aiTaskRefs[0]['model'])->toBe('kling-v1');
});

it('exposes the same live production log view as the manifest builder', function (): void {
    $module = CntModule::factory()->create();
    $task = app(TenantContext::class)->runFor(TenantKey::platform(), function () {
        $agent = AiAgent::factory()->create();

        return AiTask::factory()->create(['agent_id' => $agent->id]);
    });
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => AiTaskPayload::factory()->create(['ai_task_id' => $task->id, 'input' => ['prompt' => 'live']]));
    VidGenerationJob::factory()->create(['module_id' => $module->id, 'ai_task_id' => $task->id]);

    $built = app(BuildProductionManifest::class)->forModule(moduleId: $module->id);
    $live = app(ProductionLogView::class)->forModule(moduleId: $module->id);

    expect($live->toArray())->toEqual($built->toArray());
});

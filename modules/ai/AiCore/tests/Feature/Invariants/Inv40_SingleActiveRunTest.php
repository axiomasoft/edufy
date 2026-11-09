<?php

declare(strict_types=1);

use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Detectors\DuplicateActiveSubjectDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Lifecycle/support.php';

uses(RefreshDatabase::class)->group('AiCoreInvariants');

beforeEach(function (): void {
    seedAiTaskLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiCoreInvariants inv 40', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(aiRunDetector(fn () => app(DuplicateActiveSubjectDetector::class)->taskIds()))->toBe([]);
    });

    it('detector returns duplicate active subject tasks after index bypass', function (): void {
        $school = aiLifecycleSchool();
        $subjectId = (string) Str::uuid7();
        $first = aiCreateTask(schoolId: $school->id, attributes: [
            'agent_code' => AgentCode::HomeworkCheck->value,
            'status' => AiTaskStatus::Running->value,
            'started_at' => now(),
            'subject_type' => 'jrn_submissions',
            'subject_id' => $subjectId,
        ]);

        $second = aiInSchool(schoolId: $school->id, operation: function () use ($school, $subjectId): AiTask {
            DB::statement('DROP INDEX IF EXISTS ai_tasks_active_subject_uniq');

            return aiCreateTask(schoolId: $school->id, attributes: [
                'agent_code' => AgentCode::HomeworkCheck->value,
                'status' => AiTaskStatus::Queued->value,
                'subject_type' => 'jrn_submissions',
                'subject_id' => $subjectId,
            ]);
        });

        expect(aiRunDetector(fn () => app(DuplicateActiveSubjectDetector::class)->taskIds()))
            ->toContain($first->id, $second->id);
    });

    it('rejects a second active task for the same subject via the partial unique index', function (): void {
        $tenant = app(TenantContext::class);
        $agent = AiAgent::query()->where('code', AgentCode::HomeworkCheck->value)->firstOrFail();
        $subjectId = (string) Str::uuid7();

        $tenant->runFor(TenantKey::platform(), fn () => AiTask::factory()->create([
            'agent_id' => $agent->id,
            'agent_code' => AgentCode::HomeworkCheck->value,
            'subject_type' => 'jrn_submissions',
            'subject_id' => $subjectId,
            'status' => AiTaskStatus::Running->value,
        ]));

        expect(fn () => $tenant->runFor(TenantKey::platform(), fn () => DB::transaction(fn () => AiTask::factory()->create([
            'agent_id' => $agent->id,
            'agent_code' => AgentCode::HomeworkCheck->value,
            'subject_type' => 'jrn_submissions',
            'subject_id' => $subjectId,
            'status' => AiTaskStatus::Queued->value,
        ]))))->toThrow(UniqueConstraintViolationException::class);
    });
});

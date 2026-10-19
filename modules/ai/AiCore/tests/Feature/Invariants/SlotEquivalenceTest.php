<?php

declare(strict_types=1);

use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Infrastructure\Detectors\ActiveSlotEquivalenceDetector;
use Edufy\Kernel\Tenancy\TenantContext;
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

describe('AiCoreInvariants D94 slot equivalence', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        $detector = app(ActiveSlotEquivalenceDetector::class);

        expect(aiRunDetector(fn () => $detector->taskIdsWithoutSubjectSlot()))->toBe([])
            ->and(aiRunDetector(fn () => $detector->prescreenTaskIdsHoldingSlot()))->toBe([])
            ->and(aiRunDetector(fn () => $detector->duplicateActiveSubjectTaskIds()))->toBe([]);
    });

    it('treats every active confirmable subject run as occupying the partial unique slot', function (): void {
        $school = aiLifecycleSchool();
        $subjectId = (string) Str::uuid7();
        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'agent_code' => AgentCode::HomeworkCheck->value,
            'status' => AiTaskStatus::AwaitingConfirmation->value,
            'subject_type' => 'jrn_submissions',
            'subject_id' => $subjectId,
        ]);

        expect(aiRunDetector(fn () => app(ActiveSlotEquivalenceDetector::class)->taskIdsWithoutSubjectSlot()))->toBe([])
            ->and(aiRunDetector(fn () => app(ActiveSlotEquivalenceDetector::class)->duplicateActiveSubjectTaskIds()))->toBe([]);

        aiInSchool(schoolId: $school->id, operation: function () use ($task, $subjectId): void {
            DB::statement('DROP INDEX IF EXISTS ai_tasks_active_subject_uniq');
            aiCreateTask(schoolId: $task->school_id, attributes: [
                'agent_code' => AgentCode::HomeworkCheck->value,
                'status' => AiTaskStatus::Running->value,
                'started_at' => now(),
                'subject_type' => 'jrn_submissions',
                'subject_id' => $subjectId,
            ]);
        });

        expect(aiRunDetector(fn () => app(ActiveSlotEquivalenceDetector::class)->duplicateActiveSubjectTaskIds()))->not->toBeEmpty();
    });

    it('flags prescreen agents that hold confirmable active-subject slots', function (): void {
        $school = aiLifecycleSchool();
        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'agent_code' => AgentCode::Moderation->value,
            'status' => AiTaskStatus::Running->value,
            'started_at' => now(),
            'subject_type' => 'msg_messages',
            'subject_id' => (string) Str::uuid7(),
        ]);

        expect(aiRunDetector(fn () => app(ActiveSlotEquivalenceDetector::class)->prescreenTaskIdsHoldingSlot()))->toBe([$task->id]);
    });

    it('flags confirmable runs without subject slots as run-without-slot violations', function (): void {
        $school = aiLifecycleSchool();
        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'agent_code' => AgentCode::HomeworkCheck->value,
            'status' => AiTaskStatus::Running->value,
            'started_at' => now(),
            'subject_type' => 'jrn_submissions',
            'subject_id' => null,
        ]);

        expect(aiRunDetector(fn () => app(ActiveSlotEquivalenceDetector::class)->taskIdsWithoutSubjectSlot()))->toBe([$task->id]);
    });
});

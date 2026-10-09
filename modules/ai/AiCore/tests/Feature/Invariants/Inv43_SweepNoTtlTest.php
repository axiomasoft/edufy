<?php

declare(strict_types=1);

use AiCore\Application\Jobs\SweepStaleRunsJob;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Infrastructure\Detectors\AwaitingConfirmationSweepViolationDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

require_once __DIR__.'/../Lifecycle/support.php';

uses(RefreshDatabase::class)->group('AiCoreInvariants');

beforeEach(function (): void {
    seedAiTaskLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiCoreInvariants inv 43', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(aiRunDetector(fn () => app(AwaitingConfirmationSweepViolationDetector::class)->taskIds()))->toBe([]);
    });

    it('leaves month-old awaiting_confirmation tasks untouched by sweep', function (): void {
        $school = aiLifecycleSchool();
        $waiting = aiCreateTask(schoolId: $school->id, attributes: [
            'agent_code' => AgentCode::HomeworkCheck->value,
            'status' => AiTaskStatus::AwaitingConfirmation->value,
            'started_at' => now()->subDays(30),
            'created_at' => now()->subDays(30),
            'subject_type' => 'jrn_submissions',
            'subject_id' => (string) Str::uuid7(),
        ]);

        $swept = aiInSchool(
            schoolId: $school->id,
            operation: fn (): int => app(SweepStaleRunsJob::class)->sweep(schoolId: $school->id),
        );

        aiInSchool(schoolId: $school->id, operation: function () use ($swept, $waiting): void {
            expect($swept)->toBe(0)
                ->and($waiting->fresh()->status)->toBe(AiTaskStatus::AwaitingConfirmation)
                ->and(aiRunDetector(fn () => app(AwaitingConfirmationSweepViolationDetector::class)->taskIds()))->toBe([]);
        });
    });

    it('detector returns awaiting_confirmation rows mutated as if swept', function (): void {
        $school = aiLifecycleSchool();
        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'agent_code' => AgentCode::HomeworkCheck->value,
            'status' => AiTaskStatus::AwaitingConfirmation->value,
            'error' => 'timeout',
            'subject_type' => 'jrn_submissions',
            'subject_id' => (string) Str::uuid7(),
        ]);

        expect(aiRunDetector(fn () => app(AwaitingConfirmationSweepViolationDetector::class)->taskIds()))->toBe([$task->id]);
    });
});

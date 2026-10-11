<?php

declare(strict_types=1);

use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Infrastructure\Detectors\PartialConsumeLedgerDetector;
use AiCore\Infrastructure\Detectors\UnconfirmedDomainAttestationDetector;
use Billing\Domain\Models\CreditAccount;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Journal\Tests\Feature\Marks\JournalFixture;

require_once __DIR__.'/../Lifecycle/support.php';

uses(RefreshDatabase::class)->group('AiCoreInvariants');

beforeEach(function (): void {
    seedAiTaskLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiCoreInvariants inv 41/42', function (): void {
    it('частично: денежное плечо — P9 detector returns zero until priced failures exist', function (): void {
        expect(aiRunDetector(fn () => app(PartialConsumeLedgerDetector::class)->taskIds()))->toBe([]);
    });

    it('частично: денежное плечо — P9 flags priced terminal failures for later consume checks', function (): void {
        $school = aiLifecycleSchool();
        $account = app(TenantContext::class)->runFor(TenantKey::platform(),
            fn (): CreditAccount => CreditAccount::factory()->create([
                'holder_id' => $school->id,
                'balance' => '10.0000',
            ]),
        );
        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'status' => AiTaskStatus::Failed->value,
            'finished_at' => now(),
            'error' => 'provider',
            'credit_account_id' => $account->id,
            'credits_cost' => 2,
        ]);

        expect(aiRunDetector(fn () => app(PartialConsumeLedgerDetector::class)->taskIds()))->toBe([$task->id]);
    });

    it('inv 42 detector returns zero on a clean database slice', function (): void {
        expect(aiRunDetector(fn () => app(UnconfirmedDomainAttestationDetector::class)->markIds()))->toBe([])
            ->and(aiRunDetector(fn () => app(UnconfirmedDomainAttestationDetector::class)->submissionIds()))->toBe([]);
    });

    it('inv 42 detector returns domain rows attested before confirmation', function (): void {
        $fixture = JournalFixture::make();

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): void {
            $task = aiCreateTask(schoolId: $fixture['school']->id, attributes: [
                'status' => AiTaskStatus::AwaitingConfirmation->value,
            ]);
            $mark = Mark::withoutEvents(fn () => Mark::factory()->create([
                'school_id' => $fixture['school']->id,
                'student_id' => $fixture['student']->id,
                'class_subject_id' => $fixture['subject']->id,
                'class_session_id' => $fixture['session']->id,
                'term_id' => $fixture['term']->id,
                'scale_id' => $fixture['scale']->id,
                'source' => 'ai_confirmed',
                'ai_task_id' => $task->id,
            ]));
            $assignment = Assignment::factory()->create([
                'school_id' => $fixture['school']->id,
                'class_subject_id' => $fixture['subject']->id,
                'class_id' => $fixture['class']->id,
                'student_id' => null,
                'study_group_id' => null,
            ]);
            $submission = Submission::factory()->create([
                'school_id' => $fixture['school']->id,
                'assignment_id' => $assignment->id,
                'student_id' => $fixture['student']->id,
                'status' => 'returned',
                'ai_task_id' => $task->id,
                'mark_id' => $mark->id,
            ]);

            expect(aiRunDetector(fn () => app(UnconfirmedDomainAttestationDetector::class)->markIds()))->toBe([$mark->id])
                ->and(aiRunDetector(fn () => app(UnconfirmedDomainAttestationDetector::class)->submissionIds()))->toBe([$submission->id]);
        });
    });
});

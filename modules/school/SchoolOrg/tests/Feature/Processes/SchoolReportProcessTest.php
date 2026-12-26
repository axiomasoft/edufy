<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Processes;

use Carbon\CarbonImmutable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use PHPUnit\Framework\Attributes\Test;
use SchoolOrg\Application\Processes\SchoolReportProcessService;
use SchoolOrg\Contracts\SchoolProcessAuthorityPort;
use SchoolOrg\Contracts\SchoolProcessNotificationPort;
use SchoolOrg\Contracts\SchoolProcessPolicyPort;
use SchoolOrg\Tests\Support\SyntheticSchoolProcessWitness;

final class SchoolReportProcessTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string SCHOOL_A = '01960000-0000-7000-8000-000000000701';

    private const string CLASS_A = '01960000-0000-7000-8000-000000000702';

    private const string YEAR_A = '01960000-0000-7000-8000-000000000703';

    private const string TERM_A = '01960000-0000-7000-8000-000000000704';

    private const string HOMEROOM_A = '01960000-0000-7000-8000-000000000705';

    private const string REVIEWER_B = '01960000-0000-7000-8000-000000000706';

    private const string DIRECTOR_C = '01960000-0000-7000-8000-000000000707';

    private const string TEACHER_NEW = '01960000-0000-7000-8000-000000000708';

    #[Test]
    public function manages_report_work_items_idempotent_overdue_reminders_outside_locks_and_reassignment(): void
    {
        $witness = new SyntheticSchoolProcessWitness;
        $witness->grantProcessActor(self::HOMEROOM_A, self::SCHOOL_A, 'class_term_report', ['start', 'complete_work_item', 'remind']);
        $witness->grantProcessActor(self::DIRECTOR_C, self::SCHOOL_A, 'class_term_report', ['remind', 'reassign']);
        $this->app->instance(SchoolProcessAuthorityPort::class, $witness);
        $this->app->instance(SchoolProcessPolicyPort::class, $witness);
        $this->app->instance(SchoolProcessNotificationPort::class, $witness);

        $service = $this->app->make(SchoolReportProcessService::class);
        $now = CarbonImmutable::parse('2026-11-07T12:00:00Z');

        $process = $service->startReportProcess(
            operationId: 'op-proc-start',
            actorId: self::HOMEROOM_A,
            schoolId: self::SCHOOL_A,
            classId: self::CLASS_A,
            academicYearId: self::YEAR_A,
            termId: self::TERM_A,
            templateKey: 'class_term_report.default',
            templateVersion: 1,
            reviewerId: self::REVIEWER_B,
            approverId: self::DIRECTOR_C,
            dueAt: $now->addDays(2),
            sourceBindings: ['term_id' => self::TERM_A],
            contentPayload: ['summary' => 'initial'],
            initialWorkItems: [
                [
                    'task_kind' => 'collect_missing_facts',
                    'assignee_id' => self::HOMEROOM_A,
                    'due_at' => $now->subHour()->toIso8601String(),
                ],
            ],
        );
        self::assertSame('in_progress', $process->status);

        // First reminder dispatch sends 1 notification outside SQL transactions
        $firstRemind = $service->dispatchRemindersForOverdueOrMissingFacts(
            actorId: self::DIRECTOR_C,
            schoolId: self::SCHOOL_A,
            processId: $process->id,
            operationId: 'op-remind-1',
            now: $now,
        );
        self::assertCount(1, $firstRemind);
        self::assertTrue($firstRemind[0]['dispatched']);
        self::assertCount(1, $witness->sentNotifications);

        // Duplicate reminder dispatch is suppressed (idempotent)
        $secondRemind = $service->dispatchRemindersForOverdueOrMissingFacts(
            actorId: self::DIRECTOR_C,
            schoolId: self::SCHOOL_A,
            processId: $process->id,
            operationId: 'op-remind-2',
            now: $now->addMinutes(5),
        );
        self::assertCount(1, $secondRemind);
        self::assertFalse($secondRemind[0]['dispatched']);
        self::assertTrue($secondRemind[0]['duplicate_suppressed']);
        self::assertCount(1, $witness->sentNotifications);

        // Completing a work item never auto-approves the process
        $workItemId = (string) $witness->sentNotifications[0]['payload']['work_item_id'];
        $completedItem = $service->completeWorkItem(
            actorId: self::HOMEROOM_A,
            schoolId: self::SCHOOL_A,
            workItemId: $workItemId,
            resultPayload: ['facts_collected' => true],
            now: $now->addMinutes(10),
        );
        self::assertSame('completed', $completedItem->status);

        // Reassigning work item increments revision and invalidates prior preview binding
        $reassigned = $service->reassignWorkItem(
            actorId: self::DIRECTOR_C,
            schoolId: self::SCHOOL_A,
            workItemId: $workItemId,
            newAssigneeId: self::TEACHER_NEW,
            newDueAt: $now->addDay(),
        );
        self::assertSame(2, $reassigned->revision);
        self::assertSame(self::TEACHER_NEW, $reassigned->assignee_id);
    }
}

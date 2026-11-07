<?php

declare(strict_types=1);

namespace Contingent\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use SchoolOrg\Application\Reports\UnavailableAttendanceSourceFrontierContract;
use SchoolOrg\Contracts\AttendanceSourceFrontier;
use SchoolOrg\Contracts\AttendanceSourceFrontierUnavailable;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Contracts\ReportingCaptureCut;
use SchoolOrg\Tests\Support\SyntheticAttendanceSourceFrontierWitness;

final class AttendanceSourceFrontierTest extends TestCase
{
    private const SCHOOL = '019a0000-0000-7000-8000-000000000001';

    private const CLASS_ID = '019a0000-0000-7000-8000-000000000002';

    private const YEAR = '019a0000-0000-7000-8000-000000000003';

    private const TERM = '019a0000-0000-7000-8000-000000000004';

    private const ACTOR = '019a0000-0000-7000-8000-000000000099';

    private const EPOCH = '019a0000-0000-7000-8000-0000000000aa';

    private const LEAVE = '019a0000-0000-7000-8000-0000000000bb';

    public function test_contingent_frontier_refuses_unqualified_baseline_and_open_leaves(): void
    {
        $context = $this->context();
        $cut = new ReportingCaptureCut(self::EPOCH, '15');
        $unavailable = new UnavailableAttendanceSourceFrontierContract;

        $partial = $unavailable->qualifyContingent(
            actorId: self::ACTOR,
            context: $context,
            rosterIntervals: [],
            leaveIntervals: [],
            captureCut: $cut,
            evidence: ['invariant_gaps' => ['open_ended_leave_in_reporting_term']],
            requireComplete: false,
        );
        self::assertSame('partial', $partial->completeness);
        self::assertNull($partial->checkpoint);
        self::assertContains('verified_opening_baseline_missing', $partial->gaps);
        self::assertContains('open_ended_leave_in_reporting_term', $partial->gaps);

        $witness = SyntheticAttendanceSourceFrontierWitness::forCut($cut, $context);
        $witness->expectedRosterRevision = 'contingent.class-term-intervals.v1:1234';

        $unattestedLeave = $witness->qualifyContingent(
            actorId: self::ACTOR,
            context: $context,
            rosterIntervals: [],
            leaveIntervals: [],
            captureCut: $cut,
            evidence: [
                'open_leave_ids' => [self::LEAVE],
                'roster_revision' => 'contingent.class-term-intervals.v1:1234',
            ],
            requireComplete: false,
        );
        self::assertSame('partial', $unattestedLeave->completeness);
        self::assertContains('open_ended_leave_in_reporting_term', $unattestedLeave->gaps);

        $witness->attestedOpenLeaveIds = [self::LEAVE];
        $complete = $witness->qualifyContingent(
            actorId: self::ACTOR,
            context: $context,
            rosterIntervals: [],
            leaveIntervals: [],
            captureCut: $cut,
            evidence: [
                'open_leave_ids' => [self::LEAVE],
                'roster_revision' => 'contingent.class-term-intervals.v1:1234',
            ],
            requireComplete: true,
        );
        self::assertSame('complete', $complete->completeness);
        self::assertNotNull($complete->checkpoint);

        $frontier = new AttendanceSourceFrontier(
            selection: $context->selection,
            owner: 'Contingent',
            existingPort: 'ContingentAttendanceSourceFrontierReader.observe',
            unit: 'student_interval',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            contextRevision: $context->revision,
            sourceRevision: 'contingent.class-term-intervals.v1:1234',
            captureCut: $cut,
            completeness: $complete->completeness,
            validity: $complete->validity,
            checkpoint: $complete->checkpoint,
            missingInput: $complete->missingInput,
            gaps: $complete->gaps,
            evidence: ['roster_revision' => 'contingent.class-term-intervals.v1:1234'],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );
        self::assertTrue($frontier->isComplete());
        self::assertSame('Contingent', $frontier->reportSource()['owner']);
        self::assertSame('student_interval', $frontier->reportSource()['unit']);

        $this->expectException(AttendanceSourceFrontierUnavailable::class);
        $unavailable->qualifyContingent(
            actorId: self::ACTOR,
            context: $context,
            rosterIntervals: [],
            leaveIntervals: [],
            captureCut: $cut,
            evidence: [],
            requireComplete: true,
        );
    }

    private function context(): ClassTermContext
    {
        return new ClassTermContext(
            selection: new ClassTermSelection(self::SCHOOL, self::CLASS_ID, self::YEAR, self::TERM),
            facts: [
                'school' => ['id' => self::SCHOOL, 'name' => 'School 1', 'timezone' => 'Europe/Astrakhan', 'is_active' => true],
                'class' => ['id' => self::CLASS_ID, 'name' => '7A', 'grade' => 7, 'is_active' => true],
                'academic_year' => ['id' => self::YEAR, 'name' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31', 'is_current' => false],
                'term' => ['id' => self::TERM, 'term_type' => 'quarter', 'number' => 1, 'name' => 'Q1', 'starts_on' => '2025-09-01', 'ends_on' => '2025-10-31'],
                'calendar_days' => [],
            ],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );
    }
}

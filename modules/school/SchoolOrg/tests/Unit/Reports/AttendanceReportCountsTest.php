<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Reports;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Application\Reports\AttendanceReportDrafts;
use SchoolOrg\Contracts\AttendanceMaterializationClosure;
use SchoolOrg\Contracts\AttendanceSourceFrontier;
use SchoolOrg\Contracts\ClassTermAttendanceOpportunities;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Contracts\ReportingCaptureCut;

final class AttendanceReportCountsTest extends TestCase
{
    private const SCHOOL = '019a0000-0000-7000-8000-000000000001';

    private const CLASS_ID = '019a0000-0000-7000-8000-000000000002';

    private const YEAR = '019a0000-0000-7000-8000-000000000003';

    private const TERM = '019a0000-0000-7000-8000-000000000004';

    private const DOC_ID = '019a0000-0000-7000-8000-000000000010';

    private const AUTHOR = '019a0000-0000-7000-8000-000000000099';

    private const EDITOR = '019a0000-0000-7000-8000-000000000098';

    private const EPOCH = '019a0000-0000-7000-8000-0000000000aa';

    public function test_exact_term_totals_never_average_daily_fractions_and_keep_preview_nonconfirmable(): void
    {
        // Day 1: 1 held session, 1 student present => 1/1 = 100.00%
        // Day 2: 1 held session, 2 students (1 late, 1 absent) => 1/2 = 50.00%
        // Average of daily rates would be 75.00%, but exact term ratio is (1+1)/(1+2) = 2/3 = 66.67%!
        $drafts = new AttendanceReportDrafts;
        $context = $this->context();
        [$schoolOrg, $contingent, $closure] = $this->completeFrontiers($context, heldSessions: 2, cancelledSessions: 1);
        $opportunities = $this->opportunities(
            context: $context,
            schoolOrg: $schoolOrg,
            contingent: $contingent,
            closure: $closure,
            counts: [
                'expected' => 3,
                'present' => 1,
                'late' => 1,
                'remote' => 0,
                'absent' => 1,
                'excused' => 0,
                'unmarked' => 0,
                'held_sessions' => 2,
                'cancelled_sessions' => 1,
                'unresolved_planned_sessions' => 0,
            ],
            breakdown: [
                'present' => 1,
                'late' => 1,
                'remote' => 0,
                'absent_unexcused' => 1,
                'absent_excused' => 0,
                'absent_illness' => 0,
                'unmarked' => 0,
                'exempted' => 0,
            ],
            rows: [
                ['session_id' => '019a0000-0000-7000-8000-000000000021', 'date' => '2025-09-02', 'class_subject_id' => '019a0000-0000-7000-8000-000000000031', 'group_id' => null, 'student_id' => '019a0000-0000-7000-8000-000000000041', 'status' => 'present', 'excuse_type' => null],
                ['session_id' => '019a0000-0000-7000-8000-000000000022', 'date' => '2025-09-03', 'class_subject_id' => '019a0000-0000-7000-8000-000000000031', 'group_id' => null, 'student_id' => '019a0000-0000-7000-8000-000000000041', 'status' => 'late', 'excuse_type' => null],
                ['session_id' => '019a0000-0000-7000-8000-000000000022', 'date' => '2025-09-03', 'class_subject_id' => '019a0000-0000-7000-8000-000000000031', 'group_id' => null, 'student_id' => '019a0000-0000-7000-8000-000000000042', 'status' => 'absent', 'excuse_type' => null],
            ],
        );

        $doc = $drafts->prepareCalculatedAttendance($context, $schoolOrg, $contingent, $closure, $opportunities, self::DOC_ID, self::AUTHOR);
        self::assertSame('calculated', $doc['metric']['status']);
        self::assertSame(2, $doc['metric']['numerator']);
        self::assertSame(3, $doc['metric']['denominator']);
        self::assertSame('66.67', $doc['metric']['percent']);
        self::assertSame('complete', $doc['sources']['context']['completeness']);
        self::assertSame('complete', $doc['sources']['roster']['completeness']);
        self::assertSame('complete', $doc['sources']['attendance']['completeness']);

        $preview = $drafts->preview($doc, new DateTimeImmutable('2025-11-05T12:00:00Z'));
        self::assertFalse($preview->confirmable);
        self::assertContains('school_report_admission_unavailable', $preview->blockers);
        self::assertContains('class_term_source_read_unqualified', $preview->blockers);
    }

    public function test_empty_partial_sources_never_infer_zero_denominator_while_complete_zero_is_not_applicable(): void
    {
        $drafts = new AttendanceReportDrafts;
        $context = $this->context();
        $cut = new ReportingCaptureCut(self::EPOCH, '5');

        $partialSchoolOrg = new AttendanceSourceFrontier(
            selection: $context->selection,
            owner: 'SchoolOrg',
            existingPort: 'SchoolOrgAttendanceSourceFrontierReader.observe',
            unit: 'context',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            contextRevision: $context->revision,
            sourceRevision: 'schoolorg.class-term-group-membership-intervals.v1:1111',
            captureCut: $cut,
            completeness: 'partial',
            validity: 'current',
            checkpoint: null,
            missingInput: 'historical_group_teaching_calendar_and_session_closure_missing',
            gaps: ['historical_calendar_baseline_and_change_frontier_missing'],
            evidence: [],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );
        [, $contingent, $closure] = $this->completeFrontiers($context, heldSessions: 0, cancelledSessions: 2);
        $partialOpportunities = new ClassTermAttendanceOpportunities(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: $closure->teachingRevision,
            membershipRevision: $partialSchoolOrg->sourceRevision,
            rosterRevision: $contingent->sourceRevision,
            schoolOrgFrontierRevision: $partialSchoolOrg->revision,
            contingentFrontierRevision: $contingent->revision,
            materializationClosureRevision: $closure->revision,
            sessionInventoryRevision: $closure->sessionInventoryRevision,
            policyRevision: 'synthetic.policy.v1',
            captureCut: $cut,
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            counts: [
                'expected' => 0, 'present' => 0, 'late' => 0, 'remote' => 0, 'absent' => 0, 'excused' => 0,
                'unmarked' => 0, 'held_sessions' => 0, 'cancelled_sessions' => 2, 'unresolved_planned_sessions' => 0,
            ],
            statusBreakdown: [
                'present' => 0, 'late' => 0, 'remote' => 0, 'absent_unexcused' => 0, 'absent_excused' => 0,
                'absent_illness' => 0, 'unmarked' => 0, 'exempted' => 0,
            ],
            opportunities: [],
            completeness: 'partial',
            validity: 'current',
            checkpoint: null,
            missingInput: 'held_opportunities_attendance_and_closure_missing',
            gaps: ['historical_calendar_baseline_and_change_frontier_missing'],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );

        $partialDoc = $drafts->prepareCalculatedAttendance($context, $partialSchoolOrg, $contingent, $closure, $partialOpportunities, self::DOC_ID, self::AUTHOR);
        self::assertNull($partialDoc['counts']['expected']);
        self::assertSame('incomplete', $partialDoc['metric']['status']);
        self::assertNull($partialDoc['metric']['denominator']);

        // Now when all M1-M7 sources are complete and prove 0 held opportunities (e.g. 2 cancelled sessions):
        [$completeSchoolOrg, $completeContingent, $completeClosure] = $this->completeFrontiers($context, heldSessions: 0, cancelledSessions: 2);
        $completeZero = $this->opportunities(
            context: $context,
            schoolOrg: $completeSchoolOrg,
            contingent: $completeContingent,
            closure: $completeClosure,
            counts: [
                'expected' => 0, 'present' => 0, 'late' => 0, 'remote' => 0, 'absent' => 0, 'excused' => 0,
                'unmarked' => 0, 'held_sessions' => 0, 'cancelled_sessions' => 2, 'unresolved_planned_sessions' => 0,
            ],
            breakdown: [
                'present' => 0, 'late' => 0, 'remote' => 0, 'absent_unexcused' => 0, 'absent_excused' => 0,
                'absent_illness' => 0, 'unmarked' => 0, 'exempted' => 0,
            ],
            rows: [],
        );
        $completeZeroDoc = $drafts->prepareCalculatedAttendance($context, $completeSchoolOrg, $completeContingent, $completeClosure, $completeZero, self::DOC_ID, self::AUTHOR);
        self::assertSame(0, $completeZeroDoc['counts']['expected']);
        self::assertSame('not_applicable', $completeZeroDoc['metric']['status']);
        self::assertSame(0, $completeZeroDoc['metric']['numerator']);
        self::assertSame(0, $completeZeroDoc['metric']['denominator']);
        self::assertNull($completeZeroDoc['metric']['percent']);
    }

    public function test_unmarked_opportunities_and_reconcile_invalidation_update_revision_and_status(): void
    {
        $drafts = new AttendanceReportDrafts;
        $context = $this->context();
        [$schoolOrg, $contingent, $closure] = $this->completeFrontiers($context, heldSessions: 1, cancelledSessions: 0);
        $marked = $this->opportunities(
            context: $context,
            schoolOrg: $schoolOrg,
            contingent: $contingent,
            closure: $closure,
            counts: [
                'expected' => 1, 'present' => 1, 'late' => 0, 'remote' => 0, 'absent' => 0, 'excused' => 0,
                'unmarked' => 0, 'held_sessions' => 1, 'cancelled_sessions' => 0, 'unresolved_planned_sessions' => 0,
            ],
            breakdown: [
                'present' => 1, 'late' => 0, 'remote' => 0, 'absent_unexcused' => 0, 'absent_excused' => 0,
                'absent_illness' => 0, 'unmarked' => 0, 'exempted' => 0,
            ],
            rows: [
                ['session_id' => '019a0000-0000-7000-8000-000000000021', 'date' => '2025-09-02', 'class_subject_id' => '019a0000-0000-7000-8000-000000000031', 'group_id' => null, 'student_id' => '019a0000-0000-7000-8000-000000000041', 'status' => 'present', 'excuse_type' => null],
            ],
        );
        $v1 = $drafts->prepareCalculatedAttendance($context, $schoolOrg, $contingent, $closure, $marked, self::DOC_ID, self::AUTHOR);
        self::assertSame('calculated', $v1['metric']['status']);
        self::assertSame('100.00', $v1['metric']['percent']);

        // After attendance mark deletion, slot becomes unmarked=1 => reconcile downgrades metric to incomplete.
        $unmarked = $this->opportunities(
            context: $context,
            schoolOrg: $schoolOrg,
            contingent: $contingent,
            closure: $closure,
            counts: [
                'expected' => 1, 'present' => 0, 'late' => 0, 'remote' => 0, 'absent' => 0, 'excused' => 0,
                'unmarked' => 1, 'held_sessions' => 1, 'cancelled_sessions' => 0, 'unresolved_planned_sessions' => 0,
            ],
            breakdown: [
                'present' => 0, 'late' => 0, 'remote' => 0, 'absent_unexcused' => 0, 'absent_excused' => 0,
                'absent_illness' => 0, 'unmarked' => 1, 'exempted' => 0,
            ],
            rows: [
                ['session_id' => '019a0000-0000-7000-8000-000000000021', 'date' => '2025-09-02', 'class_subject_id' => '019a0000-0000-7000-8000-000000000031', 'group_id' => null, 'student_id' => '019a0000-0000-7000-8000-000000000041', 'status' => 'unmarked', 'excuse_type' => null],
            ],
        );
        $v2 = $drafts->reconcileCalculatedAttendance($v1, 1, self::EDITOR, $context, $schoolOrg, $contingent, $closure, $unmarked);
        self::assertSame(2, $v2['document']['revision']);
        self::assertSame($v1['document']['content_sha256'], $v2['document']['predecessor_sha256']);
        self::assertNotSame($v1['document']['content_sha256'], $v2['document']['content_sha256']);
        self::assertSame('incomplete', $v2['metric']['status']);
        self::assertNull($v2['metric']['percent']);
        self::assertSame(1, $v2['counts']['unmarked']);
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

    /**
     * @return array{AttendanceSourceFrontier, AttendanceSourceFrontier, AttendanceMaterializationClosure}
     */
    private function completeFrontiers(ClassTermContext $context, int $heldSessions, int $cancelledSessions): array
    {
        $cut = new ReportingCaptureCut(self::EPOCH, '10');
        $schoolOrg = new AttendanceSourceFrontier(
            selection: $context->selection,
            owner: 'SchoolOrg',
            existingPort: 'SchoolOrgAttendanceSourceFrontierReader.observe',
            unit: 'context',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            contextRevision: $context->revision,
            sourceRevision: 'schoolorg.class-term-group-membership-intervals.v1:aaaa',
            captureCut: $cut,
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.schoolorg.cp.v1',
            missingInput: null,
            gaps: [],
            evidence: [],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );
        $contingent = new AttendanceSourceFrontier(
            selection: $context->selection,
            owner: 'Contingent',
            existingPort: 'ContingentAttendanceSourceFrontierReader.observe',
            unit: 'student_interval',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            contextRevision: $context->revision,
            sourceRevision: 'contingent.class-term-intervals.v1:bbbb',
            captureCut: $cut,
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.contingent.cp.v1',
            missingInput: null,
            gaps: [],
            evidence: [],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );
        $closure = new AttendanceMaterializationClosure(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: 'schoolorg.class-term-teaching.v1:cccc',
            scheduleRevision: 'timetable.class-term-materialization.v1:dddd',
            sessionInventoryRevision: 'journal.class-term-session-inventory.v1:eeee',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            captureCut: $cut,
            heldSessions: $heldSessions,
            cancelledSessions: $cancelledSessions,
            unresolvedPlannedSessions: 0,
            unresolvedCrossClassSessions: 0,
            unmaterializedSlots: [],
            staleSessions: [],
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.closure.cp.v1',
            missingInput: null,
            gaps: [],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );

        return [$schoolOrg, $contingent, $closure];
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array<string, int>  $breakdown
     * @param  list<array<string, mixed>>  $rows
     */
    private function opportunities(
        ClassTermContext $context,
        AttendanceSourceFrontier $schoolOrg,
        AttendanceSourceFrontier $contingent,
        AttendanceMaterializationClosure $closure,
        array $counts,
        array $breakdown,
        array $rows,
    ): ClassTermAttendanceOpportunities {
        return new ClassTermAttendanceOpportunities(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: $closure->teachingRevision,
            membershipRevision: $schoolOrg->sourceRevision,
            rosterRevision: $contingent->sourceRevision,
            schoolOrgFrontierRevision: $schoolOrg->revision,
            contingentFrontierRevision: $contingent->revision,
            materializationClosureRevision: $closure->revision,
            sessionInventoryRevision: $closure->sessionInventoryRevision,
            policyRevision: 'synthetic.policy.v1',
            captureCut: $closure->captureCut,
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            counts: $counts,
            statusBreakdown: $breakdown,
            opportunities: $rows,
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.opportunities.cp.v1',
            missingInput: null,
            gaps: [],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );
    }
}

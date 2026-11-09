<?php

declare(strict_types=1);

namespace Journal\Tests\Unit\Reporting;

use Journal\Tests\Support\SessionProjectionFixture as F;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Application\Reports\AttendanceReportDrafts;
use SchoolOrg\Contracts\AttendanceMaterializationClosure;
use SchoolOrg\Contracts\AttendanceOpportunitiesUnavailable;
use SchoolOrg\Contracts\AttendanceSourceFrontier;
use SchoolOrg\Contracts\ClassTermAttendanceOpportunities;
use SchoolOrg\Contracts\ReportingCaptureCut;

final class AttendanceReportCountsTest extends TestCase
{
    public function test_five_statuses_and_unmarked_produce_exact_counts_and_canonical_schema_payload(): void
    {
        $context = F::context();
        $cut = new ReportingCaptureCut(F::id(90), '25');
        $rows = [
            ['session_id' => F::id(20), 'student_id' => F::id(61), 'date' => '2025-09-05', 'class_subject_id' => F::id(10), 'group_id' => null, 'status' => 'present', 'excuse_type' => null],
            ['session_id' => F::id(20), 'student_id' => F::id(62), 'date' => '2025-09-05', 'class_subject_id' => F::id(10), 'group_id' => null, 'status' => 'late', 'excuse_type' => null],
            ['session_id' => F::id(20), 'student_id' => F::id(63), 'date' => '2025-09-05', 'class_subject_id' => F::id(10), 'group_id' => null, 'status' => 'absent', 'excuse_type' => null],
            ['session_id' => F::id(21), 'student_id' => F::id(61), 'date' => '2025-09-06', 'class_subject_id' => F::id(10), 'group_id' => null, 'status' => 'excused', 'excuse_type' => 'official'],
            ['session_id' => F::id(21), 'student_id' => F::id(62), 'date' => '2025-09-06', 'class_subject_id' => F::id(10), 'group_id' => null, 'status' => 'excused', 'excuse_type' => 'sick'],
        ];
        $counts = [
            'expected' => 5,
            'present' => 1,
            'late' => 1,
            'remote' => 0,
            'absent' => 1,
            'excused' => 2,
            'unmarked' => 0,
            'held_sessions' => 2,
            'cancelled_sessions' => 1,
            'unresolved_planned_sessions' => 0,
        ];
        $breakdown = [
            'present' => 1,
            'late' => 1,
            'remote' => 0,
            'absent_unexcused' => 1,
            'absent_excused' => 1,
            'absent_illness' => 1,
            'unmarked' => 0,
            'exempted' => 1,
        ];

        $schoolOrg = new AttendanceSourceFrontier(
            selection: $context->selection,
            owner: 'SchoolOrg',
            existingPort: 'SchoolOrgAttendanceSourceFrontierReader.observe',
            unit: 'context',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            contextRevision: $context->revision,
            sourceRevision: 'schoolorg:v1',
            captureCut: $cut,
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.org.cp.v1',
            missingInput: null,
            gaps: [],
            evidence: [],
            observedAt: F::TIME,
            fetchedAt: F::TIME,
        );
        $contingent = new AttendanceSourceFrontier(
            selection: $context->selection,
            owner: 'Contingent',
            existingPort: 'ContingentAttendanceSourceFrontierReader.observe',
            unit: 'student_interval',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            contextRevision: $context->revision,
            sourceRevision: 'contingent:v1',
            captureCut: $cut,
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.cnt.cp.v1',
            missingInput: null,
            gaps: [],
            evidence: [],
            observedAt: F::TIME,
            fetchedAt: F::TIME,
        );
        $closure = new AttendanceMaterializationClosure(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: 'teaching:v1',
            scheduleRevision: 'schedule:v1',
            sessionInventoryRevision: 'inventory:v1',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            captureCut: $cut,
            heldSessions: 2,
            cancelledSessions: 1,
            unresolvedPlannedSessions: 0,
            unresolvedCrossClassSessions: 0,
            unmaterializedSlots: [],
            staleSessions: [],
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.closure.cp.v1',
            missingInput: null,
            gaps: [],
            observedAt: F::TIME,
            fetchedAt: F::TIME,
        );
        $opportunities = new ClassTermAttendanceOpportunities(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: 'teaching:v1',
            membershipRevision: 'schoolorg:v1',
            rosterRevision: 'contingent:v1',
            schoolOrgFrontierRevision: $schoolOrg->revision,
            contingentFrontierRevision: $contingent->revision,
            materializationClosureRevision: $closure->revision,
            sessionInventoryRevision: 'inventory:v1',
            policyRevision: 'policy:v1',
            captureCut: $cut,
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            counts: $counts,
            statusBreakdown: $breakdown,
            opportunities: $rows,
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.opp.cp.v1',
            missingInput: null,
            gaps: [],
            observedAt: F::TIME,
            fetchedAt: F::TIME,
        );

        $drafts = new AttendanceReportDrafts;
        $doc = $drafts->prepareCalculatedAttendance(
            context: $context,
            schoolOrgFrontier: $schoolOrg,
            contingentFrontier: $contingent,
            closure: $closure,
            opportunities: $opportunities,
            documentId: F::id(95),
            authorId: F::id(99),
        );

        self::assertSame('calculated', $doc['metric']['status']);
        self::assertSame(2, $doc['metric']['numerator']);
        self::assertSame(5, $doc['metric']['denominator']);
        self::assertSame('40.00', $doc['metric']['percent']);
        self::assertSame(64, strlen($doc['document']['content_sha256']));
    }

    public function test_mismatched_opportunity_total_or_breakdown_is_rejected(): void
    {
        $context = F::context();
        $cut = new ReportingCaptureCut(F::id(90), '25');

        $this->expectException(AttendanceOpportunitiesUnavailable::class);
        $this->expectExceptionMessage('opportunity_total_mismatch');

        new ClassTermAttendanceOpportunities(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: 'teaching:v1',
            membershipRevision: 'schoolorg:v1',
            rosterRevision: 'contingent:v1',
            schoolOrgFrontierRevision: 'org_frontier:v1',
            contingentFrontierRevision: 'cnt_frontier:v1',
            materializationClosureRevision: 'closure:v1',
            sessionInventoryRevision: 'inventory:v1',
            policyRevision: 'policy:v1',
            captureCut: $cut,
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            counts: [
                'expected' => 10,
                'present' => 1,
                'late' => 0,
                'remote' => 0,
                'absent' => 0,
                'excused' => 0,
                'unmarked' => 0,
                'held_sessions' => 1,
                'cancelled_sessions' => 0,
                'unresolved_planned_sessions' => 0,
            ],
            statusBreakdown: [
                'present' => 1,
                'late' => 0,
                'remote' => 0,
                'absent_unexcused' => 0,
                'absent_excused' => 0,
                'absent_illness' => 0,
                'unmarked' => 0,
                'exempted' => 0,
            ],
            opportunities: [],
            completeness: 'partial',
            validity: 'current',
            checkpoint: null,
            missingInput: 'held_opportunities_attendance_and_closure_missing',
            gaps: ['gap'],
            observedAt: F::TIME,
            fetchedAt: F::TIME,
        );
    }
}

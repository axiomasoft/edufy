<?php

declare(strict_types=1);

namespace Journal\Tests\Unit\Reporting;

use Journal\Tests\Support\SessionProjectionFixture as F;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Contracts\AttendanceMaterializationClosure;
use SchoolOrg\Contracts\AttendanceMaterializationClosureUnavailable;
use SchoolOrg\Contracts\AttendanceSourceFrontier;
use SchoolOrg\Contracts\ReportingCaptureCut;

final class AttendanceMaterializationClosureTest extends TestCase
{
    public function test_closed_materialization_binds_with_schoolorg_frontier_into_complete_context_source(): void
    {
        $context = F::context();
        $cut = new ReportingCaptureCut(F::id(90), '15');

        $schoolOrgFrontier = new AttendanceSourceFrontier(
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
            observedAt: F::TIME,
            fetchedAt: F::TIME,
        );

        $closureOne = new AttendanceMaterializationClosure(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: 'schoolorg.class-term-teaching.v1:bbbb',
            scheduleRevision: 'timetable.class-term-materialization.v1:cccc',
            sessionInventoryRevision: 'journal.class-term-session-inventory.v1:dddd',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            captureCut: $cut,
            heldSessions: 4,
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

        $closureTwo = new AttendanceMaterializationClosure(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: 'schoolorg.class-term-teaching.v1:bbbb',
            scheduleRevision: 'timetable.class-term-materialization.v1:cccc',
            sessionInventoryRevision: 'journal.class-term-session-inventory.v1:dddd',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            captureCut: $cut,
            heldSessions: 4,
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
            fetchedAt: '2026-11-05T19:00:00.000000Z',
        );

        self::assertSame($closureOne->revision, $closureTwo->revision);
        self::assertTrue($closureOne->isClosed());

        $contextSource = $closureOne->reportContextSource($schoolOrgFrontier);
        self::assertSame('complete', $contextSource['completeness']);
        self::assertSame('synthetic.schoolorg.cp.v1+synthetic.closure.cp.v1', $contextSource['checkpoint']);
        self::assertSame([], $contextSource['coverage']['gaps']);
    }

    public function test_unclosed_materialization_with_unmaterialized_slots_or_unresolved_planned_sessions_cannot_claim_complete(): void
    {
        $context = F::context();
        $cut = new ReportingCaptureCut(F::id(90), '15');

        $partial = new AttendanceMaterializationClosure(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: 'schoolorg.class-term-teaching.v1:bbbb',
            scheduleRevision: 'timetable.class-term-materialization.v1:cccc',
            sessionInventoryRevision: 'journal.class-term-session-inventory.v1:dddd',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            captureCut: $cut,
            heldSessions: 2,
            cancelledSessions: 0,
            unresolvedPlannedSessions: 1,
            unresolvedCrossClassSessions: 0,
            unmaterializedSlots: [['date' => '2025-09-08', 'period_id' => F::id(40)]],
            staleSessions: [],
            completeness: 'partial',
            validity: 'current',
            checkpoint: null,
            missingInput: 'historical_calendar_and_session_inventory_closure_missing',
            gaps: ['timetable_slot_unmaterialized', 'unresolved_planned_sessions_present'],
            observedAt: F::TIME,
            fetchedAt: F::TIME,
        );

        self::assertFalse($partial->isClosed());
        self::assertSame('partial', $partial->reportAttendanceSource()['completeness']);

        $this->expectException(AttendanceMaterializationClosureUnavailable::class);
        $this->expectExceptionMessage('closure_complete_with_unresolved_or_stale_slots');

        new AttendanceMaterializationClosure(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: 'schoolorg.class-term-teaching.v1:bbbb',
            scheduleRevision: 'timetable.class-term-materialization.v1:cccc',
            sessionInventoryRevision: 'journal.class-term-session-inventory.v1:dddd',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            captureCut: $cut,
            heldSessions: 2,
            cancelledSessions: 0,
            unresolvedPlannedSessions: 1,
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
    }
}

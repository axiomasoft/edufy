<?php

declare(strict_types=1);

namespace Timetable\Tests\Unit\Materialization;

use PHPUnit\Framework\TestCase;
use SchoolOrg\Contracts\AttendanceMaterializationClosure;
use SchoolOrg\Contracts\AttendanceMaterializationClosureUnavailable;
use SchoolOrg\Contracts\AttendanceSourceFrontier;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Contracts\ReportingCaptureCut;
use SchoolOrg\Contracts\TimetableMaterializationManifest;
use SchoolOrg\Contracts\TimetableMaterializationSlot;

final class AttendanceMaterializationClosureTest extends TestCase
{
    private const SCHOOL = '019a0000-0000-7000-8000-000000000001';

    private const CLASS_ID = '019a0000-0000-7000-8000-000000000002';

    private const YEAR = '019a0000-0000-7000-8000-000000000003';

    private const TERM = '019a0000-0000-7000-8000-000000000004';

    private const SUBJECT = '019a0000-0000-7000-8000-000000000005';

    private const PERIOD = '019a0000-0000-7000-8000-000000000006';

    private const EPOCH = '019a0000-0000-7000-8000-0000000000aa';

    public function test_manifest_sorts_slots_deterministically_and_rejects_duplicate_slot_keys(): void
    {
        $selection = new ClassTermSelection(self::SCHOOL, self::CLASS_ID, self::YEAR, self::TERM);
        $cut = new ReportingCaptureCut(self::EPOCH, '12');
        $slotA = new TimetableMaterializationSlot(
            date: '2025-09-02',
            classSubjectId: self::SUBJECT,
            classId: self::CLASS_ID,
            groupId: null,
            periodId: self::PERIOD,
            timetableEntryId: '019a0000-0000-7000-8000-000000000007',
            plannedTeacherId: '019a0000-0000-7000-8000-000000000008',
            roomId: null,
            status: 'planned',
            deliveryMode: 'onsite',
            applicability: 'class',
        );
        $slotB = new TimetableMaterializationSlot(
            date: '2025-09-03',
            classSubjectId: self::SUBJECT,
            classId: self::CLASS_ID,
            groupId: null,
            periodId: self::PERIOD,
            timetableEntryId: '019a0000-0000-7000-8000-000000000007',
            plannedTeacherId: '019a0000-0000-7000-8000-000000000008',
            roomId: null,
            status: 'cancelled',
            deliveryMode: 'remote',
            applicability: 'class',
            sourceDate: '2025-09-01',
        );

        $m1 = new TimetableMaterializationManifest(
            selection: $selection,
            contextRevision: 'schoolorg.class-term-context.v1:1111',
            teachingRevision: 'schoolorg.class-term-teaching.v1:2222',
            parityRule: 'iso_calendar_week',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            slots: [$slotB, $slotA],
            unresolvedCrossClassSlots: [],
            outgoingMoves: [],
            incomingMoves: [],
            dependencies: ['entries' => [], 'changes' => []],
            captureCut: $cut,
            gaps: [],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );
        $m2 = new TimetableMaterializationManifest(
            selection: $selection,
            contextRevision: 'schoolorg.class-term-context.v1:1111',
            teachingRevision: 'schoolorg.class-term-teaching.v1:2222',
            parityRule: 'iso_calendar_week',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            slots: [$slotA, $slotB],
            unresolvedCrossClassSlots: [],
            outgoingMoves: [],
            incomingMoves: [],
            dependencies: ['entries' => [], 'changes' => []],
            captureCut: $cut,
            gaps: [],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );
        self::assertSame($m1->revision, $m2->revision);
        self::assertSame('2025-09-02', $m1->slots[0]->date);

        $this->expectException(AttendanceMaterializationClosureUnavailable::class);
        $this->expectExceptionMessage('materialization_slot_duplicate');
        new TimetableMaterializationManifest(
            selection: $selection,
            contextRevision: 'schoolorg.class-term-context.v1:1111',
            teachingRevision: 'schoolorg.class-term-teaching.v1:2222',
            parityRule: 'iso_calendar_week',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            slots: [$slotA, $slotA],
            unresolvedCrossClassSlots: [],
            outgoingMoves: [],
            incomingMoves: [],
            dependencies: [],
            captureCut: $cut,
            gaps: [],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );
    }

    public function test_closure_refuses_complete_status_when_unmaterialized_or_unresolved_slots_exist(): void
    {
        $selection = new ClassTermSelection(self::SCHOOL, self::CLASS_ID, self::YEAR, self::TERM);
        $cut = new ReportingCaptureCut(self::EPOCH, '12');

        $schoolOrg = new AttendanceSourceFrontier(
            selection: $selection,
            owner: 'SchoolOrg',
            existingPort: 'SchoolOrgAttendanceSourceFrontierReader.observe',
            unit: 'context',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            contextRevision: 'schoolorg.class-term-context.v1:1111',
            sourceRevision: 'schoolorg.class-term-group-membership-intervals.v1:3333',
            captureCut: $cut,
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.schoolorg.cp',
            missingInput: null,
            gaps: [],
            evidence: [],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );
        $closed = new AttendanceMaterializationClosure(
            selection: $selection,
            contextRevision: 'schoolorg.class-term-context.v1:1111',
            teachingRevision: 'schoolorg.class-term-teaching.v1:2222',
            scheduleRevision: 'timetable.class-term-materialization.v1:4444',
            sessionInventoryRevision: 'journal.class-term-session-inventory.v1:5555',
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
            checkpoint: 'synthetic.closure.cp',
            missingInput: null,
            gaps: [],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );
        self::assertTrue($closed->isClosed());
        $contextSource = $closed->reportContextSource($schoolOrg);
        self::assertSame('complete', $contextSource['completeness']);
        self::assertSame([], $contextSource['coverage']['gaps']);

        $this->expectException(AttendanceMaterializationClosureUnavailable::class);
        $this->expectExceptionMessage('closure_complete_with_unresolved_or_stale_slots');
        new AttendanceMaterializationClosure(
            selection: $selection,
            contextRevision: 'schoolorg.class-term-context.v1:1111',
            teachingRevision: 'schoolorg.class-term-teaching.v1:2222',
            scheduleRevision: 'timetable.class-term-materialization.v1:4444',
            sessionInventoryRevision: 'journal.class-term-session-inventory.v1:5555',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            captureCut: $cut,
            heldSessions: 4,
            cancelledSessions: 1,
            unresolvedPlannedSessions: 1,
            unresolvedCrossClassSessions: 0,
            unmaterializedSlots: [],
            staleSessions: [],
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.closure.cp',
            missingInput: null,
            gaps: [],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );
    }
}

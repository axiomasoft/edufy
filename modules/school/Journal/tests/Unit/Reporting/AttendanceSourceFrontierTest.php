<?php

declare(strict_types=1);

namespace Journal\Tests\Unit\Reporting;

use InvalidArgumentException;
use Journal\Application\Reporting\ClassTermSessionInventoryMapping;
use Journal\Tests\Support\SessionProjectionFixture as F;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Application\Reports\UnavailableAttendanceSourceFrontierContract;
use SchoolOrg\Contracts\AttendanceSourceFrontier;
use SchoolOrg\Contracts\AttendanceSourceFrontierDecision;
use SchoolOrg\Contracts\AttendanceSourceFrontierUnavailable;
use SchoolOrg\Contracts\ReportingCaptureCut;
use SchoolOrg\Contracts\TimetableMaterializationManifest;

final class AttendanceSourceFrontierTest extends TestCase
{
    public function test_unavailable_frontier_contract_returns_partial_when_observing_and_fails_closed_when_required(): void
    {
        $context = F::context();
        $teaching = F::teaching($context, [], []);
        $cut = new ReportingCaptureCut(F::id(90), '12');
        $timetable = new TimetableMaterializationManifest(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: $teaching->revision,
            parityRule: 'iso_calendar_week',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            slots: [],
            unresolvedCrossClassSlots: [],
            outgoingMoves: [],
            incomingMoves: [],
            dependencies: ['entries' => [], 'changes' => [], 'holidays' => []],
            captureCut: $cut,
            gaps: ['historical_calendar_baseline_and_change_frontier_missing'],
            observedAt: F::TIME,
            fetchedAt: F::TIME,
        );
        $inventory = (new ClassTermSessionInventoryMapping)->map($teaching, [], F::TIME, F::TIME);

        $contract = new UnavailableAttendanceSourceFrontierContract;
        $partial = $contract->qualifyMaterializationClosure(
            actorId: F::id(99),
            context: $context,
            teaching: $teaching,
            timetable: $timetable,
            inventory: $inventory,
            captureCut: $cut,
            evidence: ['closure_gaps' => []],
            requireComplete: false,
        );

        self::assertSame('partial', $partial->completeness);
        self::assertNull($partial->checkpoint);
        self::assertNotEmpty($partial->gaps);

        $this->expectException(AttendanceSourceFrontierUnavailable::class);
        $this->expectExceptionMessage('verified_historical_baseline_and_source_frontier_contract_unavailable');

        $contract->qualifyMaterializationClosure(
            actorId: F::id(99),
            context: $context,
            teaching: $teaching,
            timetable: $timetable,
            inventory: $inventory,
            captureCut: $cut,
            evidence: ['closure_gaps' => []],
            requireComplete: true,
        );
    }

    public function test_frontier_value_object_produces_deterministic_revision_and_validates_invariants(): void
    {
        $context = F::context();
        $cut = new ReportingCaptureCut(F::id(90), '12');

        $one = new AttendanceSourceFrontier(
            selection: $context->selection,
            owner: 'SchoolOrg',
            existingPort: 'SchoolOrgAttendanceSourceFrontierReader.observe',
            unit: 'context',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            contextRevision: $context->revision,
            sourceRevision: 'schoolorg.class-term-group-membership-intervals.v1:1111',
            captureCut: $cut,
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.schoolorg.cp.v1',
            missingInput: null,
            gaps: [],
            evidence: ['held_sessions' => 2],
            observedAt: F::TIME,
            fetchedAt: F::TIME,
        );

        $two = new AttendanceSourceFrontier(
            selection: $context->selection,
            owner: 'SchoolOrg',
            existingPort: 'SchoolOrgAttendanceSourceFrontierReader.observe',
            unit: 'context',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            contextRevision: $context->revision,
            sourceRevision: 'schoolorg.class-term-group-membership-intervals.v1:1111',
            captureCut: $cut,
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.schoolorg.cp.v1',
            missingInput: null,
            gaps: [],
            evidence: ['held_sessions' => 2],
            observedAt: F::TIME,
            fetchedAt: '2026-11-05T18:00:00.000000Z',
        );

        self::assertSame($one->revision, $two->revision);
        self::assertTrue($one->isComplete());
        self::assertSame('complete', $one->reportSource()['completeness']);
        self::assertSame('synthetic.schoolorg.cp.v1', $one->reportSource()['checkpoint']);

        $this->expectException(InvalidArgumentException::class);
        new AttendanceSourceFrontierDecision('partial', 'current', null, 'missing_input', []);
    }
}

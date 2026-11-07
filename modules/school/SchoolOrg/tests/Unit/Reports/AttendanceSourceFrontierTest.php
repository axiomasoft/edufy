<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Reports;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Application\Reports\UnavailableAttendanceSourceFrontierContract;
use SchoolOrg\Contracts\AttendanceSourceFrontier;
use SchoolOrg\Contracts\AttendanceSourceFrontierDecision;
use SchoolOrg\Contracts\AttendanceSourceFrontierUnavailable;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervals;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Contracts\ClassTermTeachingSnapshot;
use SchoolOrg\Contracts\ReportingCaptureCut;
use SchoolOrg\Tests\Support\SyntheticAttendanceSourceFrontierWitness;

final class AttendanceSourceFrontierTest extends TestCase
{
    private const SCHOOL = '019a0000-0000-7000-8000-000000000001';

    private const CLASS_ID = '019a0000-0000-7000-8000-000000000002';

    private const YEAR = '019a0000-0000-7000-8000-000000000003';

    private const TERM = '019a0000-0000-7000-8000-000000000004';

    private const GROUP = '019a0000-0000-7000-8000-000000000005';

    private const SUBJECT = '019a0000-0000-7000-8000-000000000006';

    private const DISCIPLINE = '019a0000-0000-7000-8000-000000000007';

    private const STUDENT = '019a0000-0000-7000-8000-000000000008';

    private const MEMBER = '019a0000-0000-7000-8000-000000000009';

    private const ACTOR = '019a0000-0000-7000-8000-000000000099';

    private const EPOCH = '019a0000-0000-7000-8000-0000000000aa';

    public function test_unavailable_frontier_contract_never_promotes_current_snapshot_and_fails_closed_when_required(): void
    {
        [$context, $teaching, $memberships] = $this->fixtures();
        $cut = new ReportingCaptureCut(self::EPOCH, '42');
        $unavailable = new UnavailableAttendanceSourceFrontierContract;

        $partial = $unavailable->qualifySchoolOrg(
            actorId: self::ACTOR,
            context: $context,
            teaching: $teaching,
            memberships: $memberships,
            captureCut: $cut,
            evidence: ['defaulted_join_date_candidate_ids' => [self::MEMBER]],
            requireComplete: false,
        );
        self::assertSame('partial', $partial->completeness);
        self::assertNull($partial->checkpoint);
        self::assertContains('group_membership_defaulted_join_date_unverified', $partial->gaps);

        $this->expectException(AttendanceSourceFrontierUnavailable::class);
        $this->expectExceptionMessage('verified_historical_baseline_and_source_frontier_contract_unavailable');
        $unavailable->qualifySchoolOrg(
            actorId: self::ACTOR,
            context: $context,
            teaching: $teaching,
            memberships: $memberships,
            captureCut: $cut,
            evidence: [],
            requireComplete: true,
        );
    }

    public function test_synthetic_witness_verifies_defaulted_join_backfill_and_capture_cut_drift(): void
    {
        [$context, $teaching, $memberships] = $this->fixtures();
        $cut = new ReportingCaptureCut(self::EPOCH, '10');
        $witness = SyntheticAttendanceSourceFrontierWitness::forCut($cut, $context);
        $witness->expectedTeachingRevision = $teaching->revision;
        $witness->expectedMembershipRevision = $memberships->revision;

        // Unattested joined_at == created_at::date candidate is refused.
        $unverified = $witness->qualifySchoolOrg(
            actorId: self::ACTOR,
            context: $context,
            teaching: $teaching,
            memberships: $memberships,
            captureCut: $cut,
            evidence: ['defaulted_join_date_candidate_ids' => [self::MEMBER]],
            requireComplete: false,
        );
        self::assertSame('partial', $unverified->completeness);
        self::assertContains('group_membership_defaulted_join_date_unverified', $unverified->gaps);

        // Explicitly attesting the member ID qualifies the frontier.
        $witness->attestedDefaultedJoinMemberIds = [self::MEMBER];
        $qualified = $witness->qualifySchoolOrg(
            actorId: self::ACTOR,
            context: $context,
            teaching: $teaching,
            memberships: $memberships,
            captureCut: $cut,
            evidence: ['defaulted_join_date_candidate_ids' => [self::MEMBER]],
            requireComplete: true,
        );
        self::assertSame('complete', $qualified->completeness);
        self::assertNotNull($qualified->checkpoint);
        self::assertSame([], $qualified->gaps);

        // Post-cut mutation advancing the capture cursor invalidates the frontier as stale.
        $driftedCut = new ReportingCaptureCut(self::EPOCH, '11');
        $stale = $witness->qualifySchoolOrg(
            actorId: self::ACTOR,
            context: $context,
            teaching: $teaching,
            memberships: $memberships,
            captureCut: $driftedCut,
            evidence: ['defaulted_join_date_candidate_ids' => [self::MEMBER]],
            requireComplete: false,
        );
        self::assertSame('partial', $stale->completeness);
        self::assertSame('stale', $stale->validity);
        self::assertContains('schoolorg_frontier_capture_cut_drift', $stale->gaps);
    }

    public function test_frontier_value_object_enforces_decision_and_clock_invariants(): void
    {
        [$context, , $memberships] = $this->fixtures();
        $cut = new ReportingCaptureCut(self::EPOCH, '7');

        $complete = new AttendanceSourceFrontier(
            selection: $context->selection,
            owner: 'SchoolOrg',
            existingPort: 'SchoolOrgAttendanceSourceFrontierReader.observe',
            unit: 'context',
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            contextRevision: $context->revision,
            sourceRevision: $memberships->revision,
            captureCut: $cut,
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.checkpoint.v1',
            missingInput: null,
            gaps: [],
            evidence: ['membership_interval_count' => 1],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );
        self::assertTrue($complete->isComplete());
        self::assertSame('complete', $complete->reportSource()['completeness']);
        self::assertSame([], $complete->reportSource()['coverage']['gaps']);

        $this->expectException(InvalidArgumentException::class);
        new AttendanceSourceFrontierDecision('complete', 'current', null, null, []);
    }

    /**
     * @return array{ClassTermContext, ClassTermTeachingSnapshot, ClassTermGroupMembershipIntervals}
     */
    private function fixtures(): array
    {
        $selection = new ClassTermSelection(self::SCHOOL, self::CLASS_ID, self::YEAR, self::TERM);
        $context = new ClassTermContext(
            selection: $selection,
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
        $teaching = new ClassTermTeachingSnapshot(
            context: $context,
            groups: [[
                'id' => self::GROUP,
                'school_id' => self::SCHOOL,
                'academic_year_id' => self::YEAR,
                'class_id' => self::CLASS_ID,
                'kind' => 'language',
                'is_active' => true,
                'created_at' => '2025-08-20T00:00:00.000000Z',
                'updated_at' => '2025-08-20T00:00:00.000000Z',
            ]],
            subjects: [[
                'id' => self::SUBJECT,
                'school_id' => self::SCHOOL,
                'class_id' => null,
                'group_id' => self::GROUP,
                'discipline_id' => self::DISCIPLINE,
                'created_at' => '2025-08-20T00:00:00.000000Z',
                'updated_at' => '2025-08-20T00:00:00.000000Z',
            ]],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );
        $memberships = new ClassTermGroupMembershipIntervals(
            teaching: $teaching,
            intervals: [[
                'id' => self::MEMBER,
                'school_id' => self::SCHOOL,
                'group_id' => self::GROUP,
                'student_id' => self::STUDENT,
                'joined_at' => '2025-09-10',
                'left_at' => null,
                'created_at' => '2025-09-10T08:00:00.000000Z',
                'updated_at' => '2025-09-10T08:00:00.000000Z',
            ]],
            observedAt: '2025-11-01T10:00:00.000000Z',
            fetchedAt: '2025-11-01T10:00:01.000000Z',
        );

        return [$context, $teaching, $memberships];
    }
}

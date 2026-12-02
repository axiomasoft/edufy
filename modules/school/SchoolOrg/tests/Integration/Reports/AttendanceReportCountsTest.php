<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Integration\Reports;

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use SchoolOrg\Application\Reports\AttendanceReportDrafts;
use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Contracts\AttendanceMaterializationClosure;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\AttendanceSourceFrontierContract;
use SchoolOrg\Contracts\ClassTermAttendanceOpportunities;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ContingentAttendanceSourceFrontierReader;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Contracts\SchoolOrgAttendanceSourceFrontierReader;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Tests\Support\EnrollmentFixture;
use SchoolOrg\Tests\Support\GroupMembershipAdmissionFixture;
use SchoolOrg\Tests\Support\GroupMembershipWorld;
use SchoolOrg\Tests\Support\SyntheticAttendanceSourceFrontierWitness;

final class AttendanceReportCountsTest extends ServiceTestCase
{
    use CommittedDatabase;

    private GroupMembershipWorld $world;

    private string $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->world = GroupMembershipWorld::create();
        $this->actor = (string) Str::uuid();
        app()->instance(AttendanceGroupMembershipReadAdmission::class, new GroupMembershipAdmissionFixture);
        app()->instance(AttendanceRosterReadAdmission::class, new class implements AttendanceRosterReadAdmission
        {
            public function assertCurrent(string $actorId, ClassTermContext $context): void {}
        });
    }

    public function test_schoolorg_and_contingent_frontiers_bind_into_calculated_and_reconciled_report_drafts(): void
    {
        $studentA = (string) Str::uuid();
        $studentB = (string) Str::uuid();
        $group = $this->world->group(['kind' => 'language', 'is_active' => true]);
        $memberA = $this->world->episode($group, ['student_id' => $studentA, 'joined_at' => '2025-09-01']);

        $this->world->tenant(function () use ($studentA, $studentB): void {
            foreach ([$studentA, $studentB] as $student) {
                SchoolEnrollment::factory()->create([
                    'school_id' => $this->world->context->selection->schoolId,
                    'student_id' => $student,
                    'enrolled_at' => '2025-08-01',
                    'left_at' => null,
                    'status' => 'active',
                ]);
                StudentEnrollment::factory()->create([
                    'school_id' => $this->world->context->selection->schoolId,
                    'class_id' => $this->world->context->selection->classId,
                    'student_id' => $student,
                    'enrolled_at' => '2025-09-01',
                    'left_at' => null,
                    'is_active' => true,
                ]);
            }
        });

        $cut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());
        $witness = SyntheticAttendanceSourceFrontierWitness::forCut($cut, $this->world->context);
        app()->instance(AttendanceSourceFrontierContract::class, $witness);

        $schoolOrgFrontier = $this->world->tenant(fn () => app(SchoolOrgAttendanceSourceFrontierReader::class)->readQualified($this->world->context, $this->actor));
        $contingentFrontier = $this->world->tenant(fn () => app(ContingentAttendanceSourceFrontierReader::class)->readQualified($this->world->context, $this->actor));
        $witness->expectedMembershipRevision = $schoolOrgFrontier->sourceRevision;

        $closure = new AttendanceMaterializationClosure(
            selection: $this->world->context->selection,
            contextRevision: $this->world->context->revision,
            teachingRevision: (string) $schoolOrgFrontier->evidence['teaching_revision'],
            scheduleRevision: 'timetable.class-term-materialization.v1:'.str_repeat('a', 64),
            sessionInventoryRevision: 'journal.class-term-session-inventory.v1:'.str_repeat('b', 64),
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
            checkpoint: 'synthetic.closure.v1:'.$cut->epoch.':'.$cut->cursor,
            missingInput: null,
            gaps: [],
            observedAt: $schoolOrgFrontier->observedAt,
            fetchedAt: $schoolOrgFrontier->fetchedAt,
        );

        $opportunities = new ClassTermAttendanceOpportunities(
            selection: $this->world->context->selection,
            contextRevision: $this->world->context->revision,
            teachingRevision: $closure->teachingRevision,
            membershipRevision: $schoolOrgFrontier->sourceRevision,
            rosterRevision: $contingentFrontier->sourceRevision,
            schoolOrgFrontierRevision: $schoolOrgFrontier->revision,
            contingentFrontierRevision: $contingentFrontier->revision,
            materializationClosureRevision: $closure->revision,
            sessionInventoryRevision: $closure->sessionInventoryRevision,
            policyRevision: 'synthetic.policy.v1',
            captureCut: $cut,
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            counts: [
                'expected' => 3, 'present' => 1, 'late' => 1, 'remote' => 0, 'absent' => 0, 'excused' => 1,
                'unmarked' => 0, 'held_sessions' => 2, 'cancelled_sessions' => 1, 'unresolved_planned_sessions' => 0,
            ],
            statusBreakdown: [
                'present' => 1, 'late' => 1, 'remote' => 0, 'absent_unexcused' => 0, 'absent_excused' => 0,
                'absent_illness' => 1, 'unmarked' => 0, 'exempted' => 0,
            ],
            opportunities: [
                ['session_id' => '019a0000-0000-7000-8000-000000000101', 'date' => '2025-09-05', 'class_subject_id' => '019a0000-0000-7000-8000-000000000201', 'group_id' => null, 'student_id' => $studentA, 'status' => 'present', 'excuse_type' => null],
                ['session_id' => '019a0000-0000-7000-8000-000000000101', 'date' => '2025-09-05', 'class_subject_id' => '019a0000-0000-7000-8000-000000000201', 'group_id' => null, 'student_id' => $studentB, 'status' => 'excused', 'excuse_type' => 'sick'],
                ['session_id' => '019a0000-0000-7000-8000-000000000102', 'date' => '2025-09-06', 'class_subject_id' => '019a0000-0000-7000-8000-000000000202', 'group_id' => $group->id, 'student_id' => $studentA, 'status' => 'late', 'excuse_type' => null],
            ],
            completeness: 'complete',
            validity: 'current',
            checkpoint: 'synthetic.opportunities.v1:'.$cut->epoch.':'.$cut->cursor,
            missingInput: null,
            gaps: [],
            observedAt: $schoolOrgFrontier->observedAt,
            fetchedAt: $schoolOrgFrontier->fetchedAt,
        );

        $drafts = new AttendanceReportDrafts;
        $docId = (string) Str::uuid();
        $calculated = $drafts->prepareCalculatedAttendance(
            context: $this->world->context,
            schoolOrgFrontier: $schoolOrgFrontier,
            contingentFrontier: $contingentFrontier,
            closure: $closure,
            opportunities: $opportunities,
            documentId: $docId,
            authorId: $this->actor,
        );
        self::assertSame('calculated', $calculated['metric']['status']);
        self::assertSame(2, $calculated['metric']['numerator']);
        self::assertSame(3, $calculated['metric']['denominator']);
        self::assertSame('66.67', $calculated['metric']['percent']);

        // Delete subgroup membership and re-observe without updating witness => frontier becomes stale/partial and reconcile downgrades metric.
        $this->world->tenant(fn () => EnrollmentFixture::run(fn () => ClassGroupMember::query()->whereKey($memberA->id)->delete()));
        $staleSchoolOrg = $this->world->tenant(fn () => app(SchoolOrgAttendanceSourceFrontierReader::class)->observe($this->world->context, $this->actor));
        $staleContingent = $this->world->tenant(fn () => app(ContingentAttendanceSourceFrontierReader::class)->observe($this->world->context, $this->actor));
        self::assertSame('stale', $staleSchoolOrg->validity);

        $staleOpportunities = new ClassTermAttendanceOpportunities(
            selection: $this->world->context->selection,
            contextRevision: $this->world->context->revision,
            teachingRevision: $closure->teachingRevision,
            membershipRevision: $staleSchoolOrg->sourceRevision,
            rosterRevision: $staleContingent->sourceRevision,
            schoolOrgFrontierRevision: $staleSchoolOrg->revision,
            contingentFrontierRevision: $staleContingent->revision,
            materializationClosureRevision: $closure->revision,
            sessionInventoryRevision: $closure->sessionInventoryRevision,
            policyRevision: 'synthetic.policy.v1',
            captureCut: $staleSchoolOrg->captureCut,
            startsOn: '2025-09-01',
            endsOn: '2025-10-31',
            counts: [
                'expected' => 2, 'present' => 1, 'late' => 0, 'remote' => 0, 'absent' => 0, 'excused' => 1,
                'unmarked' => 0, 'held_sessions' => 2, 'cancelled_sessions' => 1, 'unresolved_planned_sessions' => 0,
            ],
            statusBreakdown: [
                'present' => 1, 'late' => 0, 'remote' => 0, 'absent_unexcused' => 0, 'absent_excused' => 0,
                'absent_illness' => 1, 'unmarked' => 0, 'exempted' => 0,
            ],
            opportunities: [
                ['session_id' => '019a0000-0000-7000-8000-000000000101', 'date' => '2025-09-05', 'class_subject_id' => '019a0000-0000-7000-8000-000000000201', 'group_id' => null, 'student_id' => $studentA, 'status' => 'present', 'excuse_type' => null],
                ['session_id' => '019a0000-0000-7000-8000-000000000101', 'date' => '2025-09-05', 'class_subject_id' => '019a0000-0000-7000-8000-000000000201', 'group_id' => null, 'student_id' => $studentB, 'status' => 'excused', 'excuse_type' => 'sick'],
            ],
            completeness: 'partial',
            validity: 'stale',
            checkpoint: null,
            missingInput: 'held_opportunities_attendance_and_closure_missing',
            gaps: ['schoolorg_frontier_capture_cut_drift'],
            observedAt: $staleSchoolOrg->observedAt,
            fetchedAt: $staleSchoolOrg->fetchedAt,
        );

        $reconciled = $drafts->reconcileCalculatedAttendance(
            document: $calculated,
            expectedRevision: 1,
            editorId: $this->actor,
            context: $this->world->context,
            schoolOrgFrontier: $staleSchoolOrg,
            contingentFrontier: $staleContingent,
            closure: $closure,
            opportunities: $staleOpportunities,
        );
        self::assertSame(2, $reconciled['document']['revision']);
        self::assertSame('incomplete', $reconciled['metric']['status']);
        self::assertSame('stale', $reconciled['sources']['context']['validity']);
    }
}

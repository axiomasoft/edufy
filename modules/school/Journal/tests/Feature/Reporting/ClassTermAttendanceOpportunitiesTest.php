<?php

declare(strict_types=1);

namespace Journal\Tests\Feature\Reporting;

use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use Journal\Domain\Models\Attendance;
use Journal\Infrastructure\Reporting\ClassTermAttendanceOpportunitiesEloquentReader;
use Journal\Tests\Support\SessionAdmissionFixture;
use Journal\Tests\Support\SessionInventoryWorld;
use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Contracts\AttendanceObligationPolicy;
use SchoolOrg\Contracts\AttendanceOpportunitiesUnavailable;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\AttendanceSourceFrontierContract;
use SchoolOrg\Contracts\ClassTermAttendanceOpportunitiesReader;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Tests\Support\SyntheticAttendanceObligationPolicyWitness;
use SchoolOrg\Tests\Support\SyntheticAttendanceSourceFrontierWitness;

final class ClassTermAttendanceOpportunitiesTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const ACTOR = '019a0000-0000-7000-8000-000000000099';

    private SessionInventoryWorld $world;

    protected function setUp(): void
    {
        parent::setUp();
        $this->world = SessionInventoryWorld::create();
        app()->instance(AttendanceSessionReadAdmission::class, new SessionAdmissionFixture);
        app()->instance(AttendanceRosterReadAdmission::class, new class implements AttendanceRosterReadAdmission
        {
            public function assertCurrent(string $actorId, ClassTermContext $context): void {}
        });
        app()->instance(AttendanceGroupMembershipReadAdmission::class, new class implements AttendanceGroupMembershipReadAdmission
        {
            public function assertCurrent(string $actorId, ClassTermContext $context): void {}
        });
    }

    public function test_default_production_binding_returns_partial_opportunities_and_fails_closed_when_qualified(): void
    {
        self::assertInstanceOf(
            ClassTermAttendanceOpportunitiesEloquentReader::class,
            app(ClassTermAttendanceOpportunitiesReader::class),
        );
        $this->world->session(values: ['date' => '2025-09-05', 'status' => 'held']);

        $observed = $this->world->tenant(fn () => app(ClassTermAttendanceOpportunitiesReader::class)->observe($this->world->context, self::ACTOR));
        self::assertFalse($observed->isComplete());
        self::assertSame('partial', $observed->completeness);
        self::assertNull($observed->checkpoint);

        $this->expectException(AttendanceOpportunitiesUnavailable::class);
        $this->world->tenant(fn () => app(ClassTermAttendanceOpportunitiesReader::class)->readQualified($this->world->context, self::ACTOR));
    }

    public function test_exact_dated_intersection_of_roster_subgroup_membership_and_exemptions_across_whole_and_group_sessions(): void
    {
        $studentA = (string) Str::uuid();
        $studentB = (string) Str::uuid();
        $studentC = (string) Str::uuid();

        $subgroup = $this->world->group();
        $wholeSubject = $this->world->subject();
        $groupSubject = $this->world->subject($subgroup);

        // Sessions:
        // S1: 2025-09-05 whole class (held)
        // S2: 2025-09-12 subgroup (held)
        // S3: 2025-09-19 whole class (held)
        // S4: 2025-09-20 whole class (cancelled)
        $s1 = $this->world->session($wholeSubject, ['date' => '2025-09-05', 'status' => 'held']);
        $s2 = $this->world->session($groupSubject, ['date' => '2025-09-12', 'status' => 'held']);
        $s3 = $this->world->session($wholeSubject, ['date' => '2025-09-19', 'status' => 'held']);
        $this->world->session($wholeSubject, ['date' => '2025-09-20', 'status' => 'cancelled']);

        $leaveB = $this->world->tenant(function () use ($studentA, $studentB, $studentC, $subgroup, $s1, $s2, $s3): EnrollmentLeave {
            $schoolId = $this->world->context->selection->schoolId;
            $classId = $this->world->context->selection->classId;

            // Student A: enrolled full term [2025-09-01, open), in subgroup [2025-09-01, 2025-09-15)
            SchoolEnrollment::factory()->create(['school_id' => $schoolId, 'student_id' => $studentA, 'enrolled_at' => '2025-08-01', 'left_at' => null, 'status' => 'active']);
            StudentEnrollment::factory()->create(['school_id' => $schoolId, 'class_id' => $classId, 'student_id' => $studentA, 'enrolled_at' => '2025-09-01', 'left_at' => null, 'is_active' => true]);
            ClassGroupMember::withoutTimestamps(fn () => ClassGroupMember::query()->create([
                'school_id' => $schoolId,
                'group_id' => $subgroup->id,
                'student_id' => $studentA,
                'joined_at' => '2025-09-01',
                'left_at' => '2025-09-15',
                'created_at' => '2025-08-25 10:00:00',
                'updated_at' => '2025-08-25 10:00:00',
            ]));

            // Student B: enrolled full term [2025-09-01, open), in subgroup [2025-09-10, open), on verified leave [2025-09-18, 2025-09-22] (exempt on S3!)
            $schoolB = SchoolEnrollment::factory()->create(['school_id' => $schoolId, 'student_id' => $studentB, 'enrolled_at' => '2025-08-01', 'left_at' => null, 'status' => 'active']);
            StudentEnrollment::factory()->create(['school_id' => $schoolId, 'class_id' => $classId, 'student_id' => $studentB, 'enrolled_at' => '2025-09-01', 'left_at' => null, 'is_active' => true]);
            ClassGroupMember::withoutTimestamps(fn () => ClassGroupMember::query()->create([
                'school_id' => $schoolId,
                'group_id' => $subgroup->id,
                'student_id' => $studentB,
                'joined_at' => '2025-09-10',
                'left_at' => null,
                'created_at' => '2025-08-25 10:00:00',
                'updated_at' => '2025-08-25 10:00:00',
            ]));
            $leaveB = EnrollmentLeave::factory()->create([
                'enrollment_id' => $schoolB->id,
                'school_id' => $schoolId,
                'starts_at' => '2025-09-18',
                'planned_until' => '2025-09-22',
                'ended_at' => '2025-09-22',
                'created_by' => self::ACTOR,
            ]);

            // Student C: enrolled starting 2025-09-15 (missed S1 and S2, active on S3)
            SchoolEnrollment::factory()->create(['school_id' => $schoolId, 'student_id' => $studentC, 'enrolled_at' => '2025-09-15', 'left_at' => null, 'status' => 'active']);
            StudentEnrollment::factory()->create(['school_id' => $schoolId, 'class_id' => $classId, 'student_id' => $studentC, 'enrolled_at' => '2025-09-15', 'left_at' => null, 'is_active' => true]);

            // Attendance marks on eligible opportunities:
            // S1 (2025-09-05): Student A = present, Student B = late
            Attendance::factory()->create(['school_id' => $schoolId, 'class_session_id' => $s1->id, 'student_id' => $studentA, 'date' => '2025-09-05', 'status' => 'present']);
            Attendance::factory()->create(['school_id' => $schoolId, 'class_session_id' => $s1->id, 'student_id' => $studentB, 'date' => '2025-09-05', 'status' => 'late', 'minutes_late' => 10]);

            // S2 (2025-09-12 subgroup): Student A = absent (unexcused), Student B = excused (sick)
            Attendance::factory()->create(['school_id' => $schoolId, 'class_session_id' => $s2->id, 'student_id' => $studentA, 'date' => '2025-09-12', 'status' => 'absent']);
            Attendance::factory()->create(['school_id' => $schoolId, 'class_session_id' => $s2->id, 'student_id' => $studentB, 'date' => '2025-09-12', 'status' => 'excused', 'excuse_type' => 'sick']);

            // S3 (2025-09-19): Student A = excused (family), Student B is exempted by leave, Student C is left unmarked!
            Attendance::factory()->create(['school_id' => $schoolId, 'class_session_id' => $s3->id, 'student_id' => $studentA, 'date' => '2025-09-19', 'status' => 'excused', 'excuse_type' => 'family']);

            return $leaveB;
        });

        $cut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());
        $frontierWitness = SyntheticAttendanceSourceFrontierWitness::forCut($cut, $this->world->context);
        $policyWitness = new SyntheticAttendanceObligationPolicyWitness;
        $policyWitness->verifiedExemptionLeaveIds = [$leaveB->id];
        app()->instance(AttendanceSourceFrontierContract::class, $frontierWitness);
        app()->instance(AttendanceObligationPolicy::class, $policyWitness);

        $opportunities = $this->world->tenant(fn () => app(ClassTermAttendanceOpportunitiesReader::class)->readQualified($this->world->context, self::ACTOR));
        self::assertTrue($opportunities->isComplete());
        self::assertSame([
            'expected' => 6,
            'present' => 1,
            'late' => 1,
            'remote' => 0,
            'absent' => 1,
            'excused' => 2,
            'unmarked' => 1,
            'held_sessions' => 3,
            'cancelled_sessions' => 1,
            'unresolved_planned_sessions' => 0,
        ], $opportunities->counts);
        self::assertSame([
            'present' => 1,
            'late' => 1,
            'remote' => 0,
            'absent_unexcused' => 1,
            'absent_excused' => 1,
            'absent_illness' => 1,
            'unmarked' => 1,
            'exempted' => 1,
        ], $opportunities->statusBreakdown);
    }

    public function test_attendance_mark_outside_eligible_opportunity_or_on_exempted_student_fails_closed(): void
    {
        $studentA = (string) Str::uuid();
        $unrolledStudent = (string) Str::uuid();
        $s1 = $this->world->session(values: ['date' => '2025-09-05', 'status' => 'held']);

        $this->world->tenant(function () use ($studentA, $unrolledStudent, $s1): void {
            $schoolId = $this->world->context->selection->schoolId;
            $classId = $this->world->context->selection->classId;
            SchoolEnrollment::factory()->create(['school_id' => $schoolId, 'student_id' => $studentA, 'enrolled_at' => '2025-08-01', 'left_at' => null, 'status' => 'active']);
            StudentEnrollment::factory()->create(['school_id' => $schoolId, 'class_id' => $classId, 'student_id' => $studentA, 'enrolled_at' => '2025-09-01', 'left_at' => null, 'is_active' => true]);

            // Mark for student not in class roster on 2025-09-05
            Attendance::factory()->create([
                'school_id' => $schoolId,
                'class_session_id' => $s1->id,
                'student_id' => $unrolledStudent,
                'date' => '2025-09-05',
                'status' => 'present',
            ]);
        });

        $cut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());
        app()->instance(AttendanceSourceFrontierContract::class, SyntheticAttendanceSourceFrontierWitness::forCut($cut, $this->world->context));
        app()->instance(AttendanceObligationPolicy::class, new SyntheticAttendanceObligationPolicyWitness);

        $this->expectException(AttendanceOpportunitiesUnavailable::class);
        $this->expectExceptionMessage('attendance_outside_eligible_opportunity');
        $this->world->tenant(fn () => app(ClassTermAttendanceOpportunitiesReader::class)->observe($this->world->context, self::ACTOR));
    }
}

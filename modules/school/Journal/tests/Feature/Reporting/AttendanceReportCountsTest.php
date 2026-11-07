<?php

declare(strict_types=1);

namespace Journal\Tests\Feature\Reporting;

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Tests\Support\EnrollmentFixture;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use Journal\Domain\Models\Attendance;
use Journal\Tests\Support\SessionAdmissionFixture;
use Journal\Tests\Support\SessionInventoryWorld;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Application\Reports\AttendanceReportDrafts;
use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Contracts\AttendanceObligationPolicy;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\AttendanceSourceFrontierContract;
use SchoolOrg\Contracts\ClassTermAttendanceOpportunitiesReader;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ContingentAttendanceSourceFrontierReader;
use SchoolOrg\Contracts\JournalAttendanceMaterializationClosureReader;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Contracts\SchoolOrgAttendanceSourceFrontierReader;
use SchoolOrg\Tests\Support\SyntheticAttendanceObligationPolicyWitness;
use SchoolOrg\Tests\Support\SyntheticAttendanceSourceFrontierWitness;

final class AttendanceReportCountsTest extends ServiceTestCase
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

    public function test_end_to_end_calculated_draft_and_reconcile_across_four_modules_preserve_exact_counts_and_hashes(): void
    {
        $studentA = (string) Str::uuid();
        $studentB = (string) Str::uuid();
        $subject = $this->world->subject();
        $s1 = $this->world->session($subject, ['date' => '2025-09-05', 'status' => 'held']);
        $s2 = $this->world->session($subject, ['date' => '2025-09-06', 'status' => 'held']);

        [$markA1, $markB2] = $this->world->tenant(function () use ($studentA, $studentB, $s1, $s2): array {
            $schoolId = $this->world->context->selection->schoolId;
            $classId = $this->world->context->selection->classId;

            // Student A enrolled full term; Student B enrolled starting 2025-09-06 (so Day 1 has 1 student, Day 2 has 2 students!)
            SchoolEnrollment::factory()->create(['school_id' => $schoolId, 'student_id' => $studentA, 'enrolled_at' => '2025-08-01', 'left_at' => null, 'status' => 'active']);
            StudentEnrollment::factory()->create(['school_id' => $schoolId, 'class_id' => $classId, 'student_id' => $studentA, 'enrolled_at' => '2025-09-01', 'left_at' => null, 'is_active' => true]);

            SchoolEnrollment::factory()->create(['school_id' => $schoolId, 'student_id' => $studentB, 'enrolled_at' => '2025-09-06', 'left_at' => null, 'status' => 'active']);
            StudentEnrollment::factory()->create(['school_id' => $schoolId, 'class_id' => $classId, 'student_id' => $studentB, 'enrolled_at' => '2025-09-06', 'left_at' => null, 'is_active' => true]);

            $mA1 = Attendance::factory()->create(['school_id' => $schoolId, 'class_session_id' => $s1->id, 'student_id' => $studentA, 'date' => '2025-09-05', 'status' => 'present']);
            Attendance::factory()->create(['school_id' => $schoolId, 'class_session_id' => $s2->id, 'student_id' => $studentA, 'date' => '2025-09-06', 'status' => 'late', 'minutes_late' => 5]);
            $mB2 = Attendance::factory()->create(['school_id' => $schoolId, 'class_session_id' => $s2->id, 'student_id' => $studentB, 'date' => '2025-09-06', 'status' => 'absent']);

            return [$mA1, $mB2];
        });

        $cut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());
        $frontierWitness = SyntheticAttendanceSourceFrontierWitness::forCut($cut, $this->world->context);
        app()->instance(AttendanceSourceFrontierContract::class, $frontierWitness);
        app()->instance(AttendanceObligationPolicy::class, new SyntheticAttendanceObligationPolicyWitness);

        $schoolOrgFrontier = $this->world->tenant(fn () => app(SchoolOrgAttendanceSourceFrontierReader::class)->readQualified($this->world->context, self::ACTOR));
        $contingentFrontier = $this->world->tenant(fn () => app(ContingentAttendanceSourceFrontierReader::class)->readQualified($this->world->context, self::ACTOR));
        $closure = $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->readQualified($this->world->context, self::ACTOR));
        $opportunities = $this->world->tenant(fn () => app(ClassTermAttendanceOpportunitiesReader::class)->readQualified($this->world->context, self::ACTOR));

        $drafts = new AttendanceReportDrafts;
        $docId = (string) Str::uuid();
        $v1 = $drafts->prepareCalculatedAttendance(
            context: $this->world->context,
            schoolOrgFrontier: $schoolOrgFrontier,
            contingentFrontier: $contingentFrontier,
            closure: $closure,
            opportunities: $opportunities,
            documentId: $docId,
            authorId: self::ACTOR,
        );

        self::assertSame('calculated', $v1['metric']['status']);
        self::assertSame(2, $v1['metric']['numerator']);
        self::assertSame(3, $v1['metric']['denominator']);
        self::assertSame('66.67', $v1['metric']['percent']);

        // Correct Student B's mark on Day 2 from 'absent' to 'present' and advance witness cut => reconcile updates metric to 3/3 = 100.00%
        $this->world->tenant(fn () => Attendance::withoutTimestamps(fn () => Attendance::query()->whereKey($markB2->id)->update(['status' => 'present'])));
        $frontierWitness->attestedCut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());

        $schoolOrgV2 = $this->world->tenant(fn () => app(SchoolOrgAttendanceSourceFrontierReader::class)->readQualified($this->world->context, self::ACTOR));
        $contingentV2 = $this->world->tenant(fn () => app(ContingentAttendanceSourceFrontierReader::class)->readQualified($this->world->context, self::ACTOR));
        $closureV2 = $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->readQualified($this->world->context, self::ACTOR));
        $opportunitiesV2 = $this->world->tenant(fn () => app(ClassTermAttendanceOpportunitiesReader::class)->readQualified($this->world->context, self::ACTOR));

        $v2 = $drafts->reconcileCalculatedAttendance(
            document: $v1,
            expectedRevision: 1,
            editorId: self::ACTOR,
            context: $this->world->context,
            schoolOrgFrontier: $schoolOrgV2,
            contingentFrontier: $contingentV2,
            closure: $closureV2,
            opportunities: $opportunitiesV2,
        );

        self::assertSame(2, $v2['document']['revision']);
        self::assertSame($v1['document']['content_sha256'], $v2['document']['predecessor_sha256']);
        self::assertNotSame($v1['document']['content_sha256'], $v2['document']['content_sha256']);
        self::assertSame('calculated', $v2['metric']['status']);
        self::assertSame(3, $v2['metric']['numerator']);
        self::assertSame(3, $v2['metric']['denominator']);
        self::assertSame('100.00', $v2['metric']['percent']);
    }

    public static function markAndRosterMutations(): array
    {
        return [['mark_correct'], ['mark_delete'], ['roster_shrink']];
    }

    #[DataProvider('markAndRosterMutations')]
    public function test_mark_or_roster_mutations_invalidate_opportunities_revision(string $mutation): void
    {
        $student = (string) Str::uuid();
        $session = $this->world->session(values: ['date' => '2025-09-05', 'status' => 'held']);

        [$classEnrollment, $mark] = $this->world->tenant(function () use ($student, $session): array {
            $schoolId = $this->world->context->selection->schoolId;
            $classId = $this->world->context->selection->classId;
            SchoolEnrollment::factory()->create(['school_id' => $schoolId, 'student_id' => $student, 'enrolled_at' => '2025-08-01', 'left_at' => null, 'status' => 'active']);
            $ce = StudentEnrollment::factory()->create(['school_id' => $schoolId, 'class_id' => $classId, 'student_id' => $student, 'enrolled_at' => '2025-09-01', 'left_at' => null, 'is_active' => true]);
            $m = Attendance::factory()->create(['school_id' => $schoolId, 'class_session_id' => $session->id, 'student_id' => $student, 'date' => '2025-09-05', 'status' => 'present']);

            return [$ce, $m];
        });

        $cut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());
        $frontierWitness = SyntheticAttendanceSourceFrontierWitness::forCut($cut, $this->world->context);
        app()->instance(AttendanceSourceFrontierContract::class, $frontierWitness);
        app()->instance(AttendanceObligationPolicy::class, new SyntheticAttendanceObligationPolicyWitness);

        $before = $this->world->tenant(fn () => app(ClassTermAttendanceOpportunitiesReader::class)->readQualified($this->world->context, self::ACTOR));

        $this->world->tenant(function () use ($mutation, $classEnrollment, $mark): void {
            match ($mutation) {
                'mark_correct' => Attendance::withoutTimestamps(fn () => Attendance::query()->whereKey($mark->id)->update(['status' => 'excused', 'excuse_type' => 'sick'])),
                'mark_delete' => Attendance::query()->whereKey($mark->id)->delete(),
                'roster_shrink' => (function () use ($classEnrollment, $mark): void {
                    Attendance::query()->whereKey($mark->id)->delete();
                    EnrollmentFixture::run(fn () => StudentEnrollment::withoutTimestamps(fn () => StudentEnrollment::query()->whereKey($classEnrollment->id)->update(['enrolled_at' => '2025-09-10'])));
                })(),
            };
        });
        $frontierWitness->attestedCut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());

        $after = $this->world->tenant(fn () => app(ClassTermAttendanceOpportunitiesReader::class)->readQualified($this->world->context, self::ACTOR));
        self::assertNotSame($before->revision, $after->revision);
    }
}

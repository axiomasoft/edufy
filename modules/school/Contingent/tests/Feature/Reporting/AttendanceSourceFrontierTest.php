<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Reporting;

use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Infrastructure\Reporting\ContingentAttendanceSourceFrontierEloquentReader;
use Contingent\Tests\Support\EnrollmentFixture;
use Contingent\Tests\Support\RosterAdmissionFixture;
use Contingent\Tests\Support\RosterWorld;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\AttendanceSourceFrontierContract;
use SchoolOrg\Contracts\AttendanceSourceFrontierUnavailable;
use SchoolOrg\Contracts\ContingentAttendanceSourceFrontierReader;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Tests\Support\SyntheticAttendanceSourceFrontierWitness;

final class AttendanceSourceFrontierTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const ACTOR = '019a0000-0000-7000-8000-000000000099';

    private RosterWorld $world;

    private RosterAdmissionFixture $admission;

    protected function setUp(): void
    {
        parent::setUp();
        $this->world = RosterWorld::create();
        $this->admission = new RosterAdmissionFixture;
        app()->instance(AttendanceRosterReadAdmission::class, $this->admission);
    }

    public function test_default_production_binding_returns_partial_frontier_and_fails_closed_on_qualified_read(): void
    {
        self::assertInstanceOf(
            ContingentAttendanceSourceFrontierEloquentReader::class,
            app(ContingentAttendanceSourceFrontierReader::class),
        );
        $student = (string) Str::uuid();
        $this->world->schoolEpisode($student);
        $this->world->classEpisode($student);

        $observed = $this->world->tenant(fn () => app(ContingentAttendanceSourceFrontierReader::class)->observe($this->world->context, self::ACTOR));
        self::assertFalse($observed->isComplete());
        self::assertSame('partial', $observed->completeness);
        self::assertNull($observed->checkpoint);
        self::assertContains('verified_opening_baseline_missing', $observed->gaps);
        self::assertContains('authoritative_change_frontier_missing', $observed->gaps);

        $this->expectException(AttendanceSourceFrontierUnavailable::class);
        $this->expectExceptionMessage('verified_historical_baseline_and_source_frontier_contract_unavailable');
        $this->world->tenant(fn () => app(ContingentAttendanceSourceFrontierReader::class)->readQualified($this->world->context, self::ACTOR));
    }

    public function test_default_roster_admission_denies_before_sensitive_sql(): void
    {
        app()->forgetInstance(AttendanceRosterReadAdmission::class);
        $sensitive = [];
        DB::listen(function (QueryExecuted $query) use (&$sensitive): void {
            if (str_contains($query->sql, 'idt_student_enrollments')
                || str_contains($query->sql, 'idt_school_enrollments')
                || str_contains($query->sql, 'idt_enrollment_leaves')) {
                $sensitive[] = $query->sql;
            }
        });

        try {
            $this->world->tenant(fn () => app(ContingentAttendanceSourceFrontierReader::class)->observe($this->world->context, self::ACTOR));
            self::fail('Expected roster admission denial.');
        } catch (LogicException $error) {
            self::assertSame('report_roster_read_admission_unavailable', $error->getMessage());
            self::assertSame([], $sensitive);
        }
    }

    public function test_synthetic_witness_qualifies_closed_leaves_and_refuses_unattested_open_or_overlapping_leaves(): void
    {
        $student = (string) Str::uuid();
        $school = $this->world->schoolEpisode($student);
        $this->world->classEpisode($student);

        $leave = $this->world->tenant(fn () => EnrollmentLeave::factory()->create([
            'enrollment_id' => $school->id,
            'school_id' => $this->world->context->selection->schoolId,
            'starts_at' => '2025-09-10',
            'planned_until' => '2025-09-20',
            'ended_at' => null,
            'created_by' => self::ACTOR,
        ]));

        $cut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());
        $witness = SyntheticAttendanceSourceFrontierWitness::forCut($cut, $this->world->context);
        app()->instance(AttendanceSourceFrontierContract::class, $witness);

        $unattested = $this->world->tenant(fn () => app(ContingentAttendanceSourceFrontierReader::class)->observe($this->world->context, self::ACTOR));
        self::assertFalse($unattested->isComplete());
        self::assertContains('open_ended_leave_in_reporting_term', $unattested->gaps);

        // Close the leave episode and update the witness cut => frontier is complete.
        $this->world->tenant(fn () => EnrollmentFixture::run(fn () => EnrollmentLeave::query()->whereKey($leave->id)->update(['ended_at' => '2025-09-18'])));
        $witness->attestedCut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());

        $qualified = $this->world->tenant(fn () => app(ContingentAttendanceSourceFrontierReader::class)->readQualified($this->world->context, self::ACTOR));
        self::assertTrue($qualified->isComplete());
        $witness->expectedRosterRevision = $qualified->sourceRevision;
        $witness->expectedLeavesDigest = (string) $qualified->evidence['leaves_digest'];
        self::assertNotNull($qualified->checkpoint);
        self::assertSame([$leave->id], $qualified->evidence['overlapping_leave_ids']);
        self::assertSame([], $qualified->evidence['open_leave_ids']);
    }

    public static function invalidatingMutations(): array
    {
        return [['class_insert'], ['class_correct'], ['class_delete'], ['school_correct'], ['leave_insert'], ['leave_delete']];
    }

    #[DataProvider('invalidatingMutations')]
    public function test_corrections_and_deletions_invalidate_contingent_frontier(string $mutation): void
    {
        $student = (string) Str::uuid();
        $school = $this->world->schoolEpisode($student, '2025-08-01');
        $class = $this->world->classEpisode($student, '2025-09-01');
        $leave = $this->world->tenant(fn () => EnrollmentLeave::factory()->create([
            'enrollment_id' => $school->id,
            'school_id' => $this->world->context->selection->schoolId,
            'starts_at' => '2025-09-10',
            'planned_until' => '2025-09-15',
            'ended_at' => '2025-09-15',
            'created_by' => self::ACTOR,
        ]));

        $cut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());
        $witness = SyntheticAttendanceSourceFrontierWitness::forCut($cut, $this->world->context);
        app()->instance(AttendanceSourceFrontierContract::class, $witness);

        $qualified = $this->world->tenant(fn () => app(ContingentAttendanceSourceFrontierReader::class)->readQualified($this->world->context, self::ACTOR));
        self::assertTrue($qualified->isComplete());
        $witness->expectedRosterRevision = $qualified->sourceRevision;
        $witness->expectedLeavesDigest = (string) $qualified->evidence['leaves_digest'];

        $this->world->tenant(function () use ($mutation, $school, $class, $leave): void {
            $newStudent = (string) Str::uuid();
            match ($mutation) {
                'class_insert' => (function () use ($newStudent): void {
                    $this->world->schoolEpisode($newStudent);
                    $this->world->classEpisode($newStudent);
                })(),
                'class_correct' => EnrollmentFixture::run(fn () => StudentEnrollment::withoutTimestamps(fn () => StudentEnrollment::query()->whereKey($class->id)->update(['enrolled_at' => '2025-09-03']))),
                'class_delete' => EnrollmentFixture::run(fn () => StudentEnrollment::query()->whereKey($class->id)->delete()),
                'school_correct' => EnrollmentFixture::run(fn () => SchoolEnrollment::withoutTimestamps(fn () => SchoolEnrollment::query()->whereKey($school->id)->update(['enrolled_at' => '2025-08-15']))),
                'leave_insert' => EnrollmentLeave::factory()->create([
                    'enrollment_id' => $school->id,
                    'school_id' => $this->world->context->selection->schoolId,
                    'starts_at' => '2025-10-01',
                    'planned_until' => '2025-10-05',
                    'ended_at' => '2025-10-05',
                    'created_by' => self::ACTOR,
                ]),
                'leave_delete' => EnrollmentFixture::run(fn () => EnrollmentLeave::query()->whereKey($leave->id)->delete()),
            };
        });

        $after = $this->world->tenant(fn () => app(ContingentAttendanceSourceFrontierReader::class)->observe($this->world->context, self::ACTOR));
        self::assertFalse($after->isComplete());
        self::assertSame('stale', $after->validity);
        self::assertNotSame($qualified->revision, $after->revision);

        $this->expectException(AttendanceSourceFrontierUnavailable::class);
        $this->world->tenant(fn () => app(ContingentAttendanceSourceFrontierReader::class)->readQualified($this->world->context, self::ACTOR));
    }
}

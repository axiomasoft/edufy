<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Reporting;

use Contingent\Contracts\ClassRosterIntervals;
use Contingent\Contracts\ClassRosterIntervalsReader;
use Contingent\Contracts\RosterIntervalsUnavailable;
use Contingent\Domain\Models\ReportingSourceObservation;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Infrastructure\Reporting\ClassRosterIntervalsEloquentReader;
use Contingent\Tests\Support\EnrollmentFixture;
use Contingent\Tests\Support\RosterAdmissionFixture;
use Contingent\Tests\Support\RosterWorld;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Domain\Models\SchoolClass;

final class ClassRosterIntervalsReaderTest extends ServiceTestCase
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

    public function test_actual_binding_retains_departed_students_and_never_records_a_reporting_checkpoint(): void
    {
        self::assertInstanceOf(ClassRosterIntervalsEloquentReader::class, app(ClassRosterIntervalsReader::class));
        $gone = (string) Str::uuid();
        $present = (string) Str::uuid();
        $this->world->schoolEpisode($gone, left: '2025-09-15');
        $this->world->classEpisode($gone, left: '2025-09-15');
        $this->world->schoolEpisode($present);
        $this->world->classEpisode($present);
        $one = $this->read();
        $two = $this->read($one->revision);
        self::assertSame($one->revision, $two->revision);
        $ids = array_column($one->intervals, 'student_id');
        sort($ids);
        $expected = [$gone, $present];
        sort($expected);
        self::assertSame($expected, $ids);
        self::assertSame('partial', $one->reportSource()['completeness']);
        self::assertNull($one->reportSource()['checkpoint']);
        self::assertLessThanOrEqual($one->fetchedAt, $one->observedAt);
        self::assertCount(4, $this->admission->calls);
        self::assertSame(0, $this->world->tenant(fn () => ReportingSourceObservation::query()->count()));
        self::assertSame(0, DB::transactionLevel());
    }

    public function test_half_open_boundaries_reentry_and_class_transfer_do_not_use_current_active_roster(): void
    {
        $student = (string) Str::uuid();
        $this->world->schoolEpisode($student);
        $this->world->classEpisode($student, left: '2025-09-15');
        $this->world->classEpisode($student, '2025-09-15', '2025-10-01', $this->world->otherClass());
        $this->world->classEpisode($student, '2025-10-01');
        $lastDay = (string) Str::uuid();
        $this->world->schoolEpisode($lastDay);
        $this->world->classEpisode($lastDay, '2025-10-31');
        $before = (string) Str::uuid();
        $this->world->classEpisode($before, '2025-08-01', '2025-09-01');
        $after = (string) Str::uuid();
        $this->world->classEpisode($after, '2025-11-01');
        $zero = (string) Str::uuid();
        $this->world->classEpisode($zero, '2025-09-20', '2025-09-20');
        $foreign = RosterWorld::create();
        $foreign->schoolEpisode((string) Str::uuid());
        $foreign->classEpisode((string) Str::uuid());
        $result = $this->read();
        self::assertCount(3, $result->intervals);
        self::assertCount(2, array_filter($result->intervals, fn ($row) => $row['student_id'] === $student));
        self::assertSame([], array_values(array_intersect([$before, $after, $zero], array_column($result->intervals, 'student_id'))));
        $last = array_values(array_filter($result->intervals, fn ($row) => $row['student_id'] === $lastDay))[0];
        self::assertSame(['2025-10-31', '2025-11-01'], [$last['from_inclusive'], $last['until_exclusive']]);
    }

    public function test_real_default_admission_denies_before_any_sensitive_source_sql(): void
    {
        app()->forgetInstance(AttendanceRosterReadAdmission::class);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (str_contains($query->sql, 'idt_student_enrollments') || str_contains($query->sql, 'idt_school_enrollments')) {
                $queries[] = $query->sql;
            }
        });
        $this->failure(fn () => $this->read(), LogicException::class, 'report_roster_read_admission_unavailable');
        self::assertSame([], $queries);
    }

    public function test_wrong_unset_and_platform_tenant_fail_before_sql_or_admission(): void
    {
        $reader = app(ClassRosterIntervalsReader::class);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        foreach ([TenantKey::platform(), new TenantKey('school', (string) Str::uuid()), new TenantKey('person', (string) Str::uuid())] as $key) {
            $this->failure(fn () => app(TenantContext::class)->runFor($key, fn () => $reader->read($this->world->context, self::ACTOR)), LogicException::class);
        }
        app(TenantContext::class)->clear();
        $this->failure(fn () => $reader->read($this->world->context, self::ACTOR), LogicException::class);
        self::assertSame([], $queries);
        self::assertSame([], $this->admission->calls);
    }

    public static function invalidRows(): array
    {
        return [['orphan', 'school_episode_coverage_mismatch'], ['short_school', 'school_episode_coverage_mismatch'],
            ['school_overlap', 'school_episode_ambiguous'], ['class_overlap', 'class_episode_ambiguous'],
            ['reversed', 'enrollment_date_order_invalid']];
    }

    #[DataProvider('invalidRows')]
    public function test_actual_retained_integrity_failures_are_not_silently_trimmed(string $kind, string $reason): void
    {
        $student = (string) Str::uuid();
        $this->world->classEpisode($student, $kind === 'reversed' ? '2025-09-20' : '2025-09-01', $kind === 'reversed' ? '2025-09-10' : null);
        if ($kind !== 'orphan') {
            $this->world->schoolEpisode($student, left: $kind === 'short_school' ? '2025-10-31' : null);
        }
        if ($kind === 'school_overlap') {
            $this->world->schoolEpisode($student, '2025-09-15', '2025-10-01');
        }
        if ($kind === 'class_overlap') {
            $this->world->classEpisode($student, '2025-09-15', '2025-10-01', $this->world->otherClass());
        }
        $this->failure(fn () => $this->read(), RosterIntervalsUnavailable::class, $reason);
        self::assertSame(0, DB::transactionLevel());
    }

    public function test_corrections_inserts_deletes_and_school_dependencies_change_exact_revision(): void
    {
        $student = (string) Str::uuid();
        $school = $this->world->schoolEpisode($student);
        $class = $this->world->classEpisode($student, left: '2025-09-15');
        $one = $this->read();
        $this->world->tenant(fn () => EnrollmentFixture::run(fn () => StudentEnrollment::withoutTimestamps(fn () => StudentEnrollment::query()->whereKey($class->id)->update(['left_at' => '2025-09-20']))));
        $this->failure(fn () => $this->read($one->revision), RosterIntervalsUnavailable::class, 'roster_changed');
        $two = $this->read();
        self::assertSame('2025-09-20', $two->intervals[0]['until_exclusive']);
        $this->world->tenant(fn () => EnrollmentFixture::run(fn () => SchoolEnrollment::withoutTimestamps(fn () => SchoolEnrollment::query()->whereKey($school->id)->update(['enrolled_at' => '2025-08-02']))));
        $this->failure(fn () => $this->read($two->revision), RosterIntervalsUnavailable::class, 'roster_changed');
        $three = $this->read();
        $this->world->tenant(fn () => EnrollmentFixture::run(fn () => StudentEnrollment::query()->whereKey($class->id)->delete()));
        $this->failure(fn () => $this->read($three->revision), RosterIntervalsUnavailable::class, 'roster_changed');
        $empty = $this->read();
        self::assertSame([], $empty->intervals);
        self::assertSame('partial', $empty->reportSource()['completeness']);
        $this->world->classEpisode($student, '2025-09-10');
        $this->failure(fn () => $this->read($empty->revision), RosterIntervalsUnavailable::class, 'roster_changed');
    }

    public function test_primary_scan_overflow_and_invalid_limits_are_explicit_refusals(): void
    {
        foreach (range(1, 2) as $number) {
            $student = (string) Str::uuid();
            $this->world->schoolEpisode($student);
            $this->world->classEpisode($student);
        }
        $this->failure(fn () => $this->read(limit: 1), RosterIntervalsUnavailable::class, 'roster_scan_limit');
        $this->failure(fn () => $this->read(limit: 0), \InvalidArgumentException::class);
        $this->failure(fn () => $this->read(limit: 10001), \InvalidArgumentException::class);
        self::assertSame(0, DB::transactionLevel());
    }

    public function test_dependency_class_and_school_scans_cannot_return_truncated_success(): void
    {
        $student = (string) Str::uuid();
        $this->world->schoolEpisode($student);
        $this->world->classEpisode($student, '2025-09-15');
        $other = $this->world->classEpisode($student, '2025-09-01', '2025-09-15', $this->world->otherClass());
        $this->failure(fn () => $this->read(limit: 1), RosterIntervalsUnavailable::class, 'roster_scan_limit');
        $this->world->tenant(fn () => EnrollmentFixture::run(fn () => StudentEnrollment::query()->whereKey($other->id)->delete()));
        $this->world->schoolEpisode($student, '2025-09-01', '2025-09-10');
        $this->failure(fn () => $this->read(limit: 1), RosterIntervalsUnavailable::class, 'roster_scan_limit');
    }

    public function test_academic_leave_status_now_does_not_remove_retained_class_history(): void
    {
        $student = (string) Str::uuid();
        $school = $this->world->schoolEpisode($student);
        $this->world->classEpisode($student, left: '2025-09-15');
        $this->world->tenant(fn () => EnrollmentFixture::run(fn () => SchoolEnrollment::query()->whereKey($school->id)->update(['status' => 'academic_leave'])));
        $snapshot = $this->read();
        self::assertCount(1, $snapshot->intervals);
        self::assertSame('2025-09-15', $snapshot->intervals[0]['until_exclusive']);
        self::assertSame('partial', $snapshot->reportSource()['completeness']);
    }

    public function test_actual_pg_failure_redacts_sensitive_bindings_and_never_reuses_a_positive(): void
    {
        $student = (string) Str::uuid();
        $this->world->schoolEpisode($student);
        $this->world->classEpisode($student);
        $before = $this->read();
        $failed = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$failed): void {
            if (! $failed && str_contains($query, 'from "idt_school_enrollments"')) {
                $failed = true;
                // Real undefined-table failure in the reader's temporary transaction, restored by rollback.
                DB::statement('SET LOCAL search_path TO pg_catalog');
            }
        });
        try {
            $this->read($before->revision);
            self::fail('Expected owning PostgreSQL failure.');
        } catch (RosterIntervalsUnavailable $error) {
            self::assertSame('roster_source_unavailable', $error->getMessage());
            self::assertStringNotContainsString($student, (string) $error);
            self::assertNull($error->getPrevious());
        }
        self::assertTrue($failed);
        self::assertSame(0, DB::transactionLevel());
        self::assertSame($before->revision, $this->read()->revision);
    }

    public function test_ambient_transaction_is_refused_before_admission_io(): void
    {
        DB::transaction(fn () => $this->failure(fn () => $this->read(), LogicException::class));
        self::assertSame([], $this->admission->calls);
    }

    public function test_changed_context_is_refused_before_sensitive_source_sql(): void
    {
        $this->world->tenant(fn () => SchoolClass::query()->whereKey($this->world->context->selection->classId)->update(['name' => 'Corrected']));
        $this->failure(fn () => $this->read(), \DomainException::class, 'context_changed');
        self::assertSame([], $this->admission->calls);
    }

    public function test_admission_denied_after_collection_prevents_returning_an_old_positive(): void
    {
        $student = (string) Str::uuid();
        $this->world->schoolEpisode($student);
        $this->world->classEpisode($student);
        $sawSource = false;
        DB::listen(function (QueryExecuted $query) use (&$sawSource): void {
            if (str_contains($query->sql, 'from "idt_student_enrollments"')) {
                $sawSource = true;
                $this->admission->denied = true;
            }
        });
        $this->failure(fn () => $this->read(), LogicException::class, 'fixture_current_report_authority_denied');
        self::assertTrue($sawSource);
        self::assertCount(2, $this->admission->calls);
        self::assertSame(0, DB::transactionLevel());
    }

    public function test_interleaved_commit_preserves_one_enrollment_generation_and_next_reuse_fails(): void
    {
        $student = (string) Str::uuid();
        $school = $this->world->schoolEpisode($student, '2025-09-01');
        $class = $this->world->classEpisode($student);
        $before = $this->read();
        $this->writerConnection();
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $school, $class): void {
            if ($changed || $query->connectionName === 'roster_writer' || ! str_contains($query->sql, 'from "idt_student_enrollments"')) {
                return;
            }
            $changed = true;
            self::assertSame('repeatable read', DB::selectOne('SHOW transaction_isolation')->transaction_isolation);
            self::assertSame('on', DB::selectOne('SHOW transaction_read_only')->transaction_read_only);
            $this->world->tenant(fn () => EnrollmentFixture::run(fn () => DB::connection('roster_writer')->transaction(function () use ($school, $class): void {
                StudentEnrollment::on('roster_writer')->whereKey($class->id)->update(['enrolled_at' => '2025-09-05']);
                SchoolEnrollment::on('roster_writer')->whereKey($school->id)->update(['enrolled_at' => '2025-09-05']);
            })));
        });
        $coherent = $this->read();
        self::assertTrue($changed);
        self::assertSame($before->revision, $coherent->revision);
        self::assertSame('2025-09-01', $coherent->intervals[0]['from_inclusive']);
        $next = $this->read();
        self::assertSame('2025-09-05', $next->intervals[0]['from_inclusive']);
        $this->failure(fn () => $this->read($before->revision), RosterIntervalsUnavailable::class, 'roster_changed');
    }

    public function test_context_change_during_collection_does_not_disclose_intervals(): void
    {
        $student = (string) Str::uuid();
        $this->world->schoolEpisode($student);
        $this->world->classEpisode($student);
        $this->writerConnection();
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed): void {
            if ($changed || $query->connectionName === 'roster_writer' || ! str_contains($query->sql, 'from "idt_student_enrollments"')) {
                return;
            }
            $changed = true;
            $this->world->tenant(fn () => SchoolClass::on('roster_writer')->whereKey($this->world->context->selection->classId)->update(['name' => 'Changed during roster scan']));
        });
        $this->failure(fn () => $this->read(), \DomainException::class, 'context_changed');
        self::assertTrue($changed);
        self::assertCount(1, $this->admission->calls);
    }

    private function writerConnection(): void
    {
        config()->set('database.connections.roster_writer', config('database.connections.'.config('database.default')));
    }

    private function read(?string $expected = null, int $limit = 10000): ClassRosterIntervals
    {
        return $this->world->tenant(fn () => app(ClassRosterIntervalsReader::class)->read($this->world->context, self::ACTOR, $expected, $limit));
    }

    private function failure(callable $work, string $class, ?string $reason = null): void
    {
        try {
            $work();
        } catch (\Throwable $error) {
            self::assertInstanceOf($class, $error);
            if ($reason !== null) {
                self::assertSame($reason, $error->getMessage());
            }

            return;
        }
        self::fail('Expected source refusal.');
    }
}

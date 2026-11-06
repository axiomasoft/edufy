<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Reports;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Application\Reports\AttendanceReportContextDrafts;
use SchoolOrg\Application\Reports\AttendanceReportDrafts;
use SchoolOrg\Application\Reports\ContextSnapshotUnavailable;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Infrastructure\ClassTermContextEloquentReader;

final class ClassTermContextReaderTest extends ServiceTestCase
{
    use CommittedDatabase;

    private ClassTermSelection $selected;

    protected function setUp(): void
    {
        parent::setUp();
        $school = School::factory()->create(['name' => 'Owning school', 'timezone' => 'Europe/Astrakhan']);
        $this->selected = $this->inSchool($school->id, function () use ($school): ClassTermSelection {
            $year = AcademicYear::factory()->create(['school_id' => $school->id, 'name' => '2025/2026',
                'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31', 'is_current' => false]);
            AcademicYear::factory()->create(['school_id' => $school->id, 'is_current' => true]);
            $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'grade' => 7]);
            $term = AcademicTerm::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id,
                'starts_on' => '2025-09-01', 'ends_on' => '2025-10-31', 'name' => 'First school quarter', 'grade_from' => 5, 'grade_to' => 9]);

            return new ClassTermSelection($school->id, $class->id, $year->id, $term->id);
        });
    }

    public function test_actual_binding_reads_selected_year_labels_dates_and_native_draft(): void
    {
        self::assertInstanceOf(ClassTermContextEloquentReader::class, app(ClassTermContextReader::class));
        $one = $this->read();
        $two = $this->read($one->revision);
        self::assertSame($one->revision, $two->revision);
        self::assertSame('2025/2026', $one->facts['academic_year']['name']);
        self::assertFalse($one->facts['academic_year']['is_current']);
        self::assertSame('First school quarter', $one->facts['term']['name']);
        self::assertSame(1, $one->facts['term']['number']);
        self::assertSame([5, 9], [$one->facts['term']['grade_from'], $one->facts['term']['grade_to']]);
        self::assertSame('Europe/Astrakhan', $one->reportScope()['timezone']);
        self::assertLessThanOrEqual($one->fetchedAt, $one->observedAt);
        self::assertSame([], $one->facts['calendar']);
        self::assertSame('partial', $one->reportSource()['completeness']);
        self::assertNull($one->reportSource()['checkpoint']);
        $result = $this->inSchool($this->selected->schoolId, fn () => app(AttendanceReportContextDrafts::class)
            ->prepare($this->selected, (string) Str::uuid(), (string) Str::uuid(), $one->revision));
        self::assertSame($this->selected, $result['selected']);
        self::assertSame($one->revision, $result['document']['sources']['context']['source_revision']);
        self::assertSame('incomplete', $result['document']['metric']['status']);
        self::assertFalse(app(AttendanceReportDrafts::class)->preview($result['document'], new \DateTimeImmutable('now'))->confirmable);
        self::assertSame(0, DB::transactionLevel());
    }

    public function test_explicit_tenant_is_required_and_other_school_is_refused_before_sql(): void
    {
        $reader = app(ClassTermContextReader::class);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        foreach ([TenantKey::platform(), new TenantKey('school', (string) Str::uuid()), new TenantKey('person', (string) Str::uuid())] as $key) {
            $this->expectFailure(fn () => app(TenantContext::class)->runFor($key, fn () => $reader->read($this->selected)), LogicException::class);
        }
        app(TenantContext::class)->clear();
        $this->expectFailure(fn () => $reader->read($this->selected), LogicException::class);
        self::assertSame([], $queries);
    }

    public static function invalidFacts(): array
    {
        return [
            ['school', ['is_active' => false], 'context_inactive'],
            ['class', ['is_active' => false], 'context_inactive'],
            ['class', ['grade' => null], 'class_grade_unknown_or_invalid'],
            ['class', ['grade' => 12], 'class_grade_unknown_or_invalid'],
            ['school', ['timezone' => 'Mars/Unknown'], 'school_timezone_invalid'],
            ['school', ['timezone' => '+04:00'], 'school_timezone_invalid'],
            ['term', ['grade_from' => 8, 'grade_to' => 11], 'term_grade_mismatch'],
            ['term', ['term_type' => 'semester'], 'term_scheme_or_number_invalid'],
            ['term', ['number' => 5], 'term_scheme_or_number_invalid'],
            ['term', ['starts_on' => '2025-08-31'], 'term_outside_year'],
            ['term', ['ends_on' => '2026-09-01'], 'term_outside_year'],
        ];
    }

    #[DataProvider('invalidFacts')]
    public function test_rejects_actual_invalid_owner_facts(string $row, array $change, string $reason): void
    {
        $this->inSchool($this->selected->schoolId, function () use ($row, $change): void {
            [$model, $id] = match ($row) {
                'school' => [School::class, $this->selected->schoolId],
                'class' => [SchoolClass::class, $this->selected->classId],
                'term' => [AcademicTerm::class, $this->selected->termId],
            };
            $model::query()->whereKey($id)->update($change);
        });
        $this->expectFailure(fn () => $this->read(), ContextSnapshotUnavailable::class, $reason);
        self::assertSame(0, DB::transactionLevel());
    }

    public function test_rejects_absence_and_exact_class_year_term_mismatches_without_substitution(): void
    {
        foreach (['class', 'year', 'term'] as $missing) {
            $bad = new ClassTermSelection($this->selected->schoolId, $missing === 'class' ? (string) Str::uuid() : $this->selected->classId,
                $missing === 'year' ? (string) Str::uuid() : $this->selected->academicYearId,
                $missing === 'term' ? (string) Str::uuid() : $this->selected->termId);
            $this->expectFailure(fn () => $this->readSelection($bad), ContextSnapshotUnavailable::class);
        }
        $foreign = School::factory()->create();
        $foreignClass = $this->inSchool($foreign->id, function () use ($foreign): SchoolClass {
            $year = AcademicYear::factory()->create(['school_id' => $foreign->id]);

            return SchoolClass::factory()->create(['school_id' => $foreign->id, 'academic_year_id' => $year->id]);
        });
        $this->expectFailure(fn () => $this->readSelection(new ClassTermSelection($this->selected->schoolId, $foreignClass->id,
            $foreignClass->academic_year_id, $this->selected->termId)), ContextSnapshotUnavailable::class);
        // The schema has individual FKs; the reader must also reject a current cross-year class.
        $this->inSchool($this->selected->schoolId, function (): void {
            $otherYear = AcademicYear::query()->where('is_current', true)->firstOrFail();
            SchoolClass::query()->whereKey($this->selected->classId)->update(['academic_year_id' => $otherYear->id]);
        });
        $this->expectFailure(fn () => $this->read(), ContextSnapshotUnavailable::class, 'context_scope_mismatch');
    }

    public function test_rejects_overlapping_or_duplicate_number_terms_instead_of_taking_first(): void
    {
        $this->inSchool($this->selected->schoolId, fn () => AcademicTerm::factory()->create([
            'school_id' => $this->selected->schoolId, 'academic_year_id' => $this->selected->academicYearId,
            'number' => 2, 'grade_from' => 6, 'grade_to' => 8, 'starts_on' => '2025-10-31', 'ends_on' => '2025-12-31']));
        $this->expectFailure(fn () => $this->read(), ContextSnapshotUnavailable::class, 'term_ambiguous');
        $this->inSchool($this->selected->schoolId, fn () => AcademicTerm::query()->where('number', 2)
            ->update(['number' => 1, 'starts_on' => '2025-11-01']));
        $this->expectFailure(fn () => $this->read(), ContextSnapshotUnavailable::class, 'term_ambiguous');
    }

    public function test_calendar_scopes_and_changes_deletes_are_bound_to_current_revision(): void
    {
        $initial = $this->read();
        $this->inSchool($this->selected->schoolId, function (): void {
            $this->day('2025-09-01');
            $this->day('2025-09-01', ['grade' => 7]);
            $this->day('2025-10-31', ['class_id' => $this->selected->classId, 'day_type' => 'study_moved', 'moved_from_weekday' => 6]);
            $this->day('2025-10-01', ['grade' => 8]);
            $this->day('2025-11-01');
        });
        $current = $this->read();
        self::assertCount(3, $current->facts['calendar']);
        self::assertNotSame($initial->revision, $current->revision);
        self::assertSame(6, array_values(array_filter($current->facts['calendar'], fn ($day) => $day['day_type'] === 'study_moved'))[0]['moved_from_weekday']);
        $this->expectFailure(fn () => $this->read($initial->revision), ContextSnapshotUnavailable::class, 'context_changed');
        // Updating without updated_at still changes the bound projection.
        $this->inSchool($this->selected->schoolId, fn () => CalendarDay::withoutTimestamps(fn () => CalendarDay::query()->where('grade', 7)->update(['day_type' => 'quarantine'])));
        $changed = $this->read();
        self::assertNotSame($current->revision, $changed->revision);
        $this->inSchool($this->selected->schoolId, fn () => CalendarDay::query()->where('grade', 7)->delete());
        $this->expectFailure(fn () => $this->read($changed->revision), ContextSnapshotUnavailable::class, 'context_changed');
        $deleted = $this->read();
        self::assertCount(2, $deleted->facts['calendar']);
        $this->inSchool($this->selected->schoolId, fn () => AcademicTerm::query()->whereKey($this->selected->termId)->delete());
        $this->expectFailure(fn () => $this->read($deleted->revision), ContextSnapshotUnavailable::class, 'term_absent_or_ambiguous');
    }

    public function test_applicable_calendar_row_of_another_year_is_integrity_failure(): void
    {
        $this->inSchool($this->selected->schoolId, function (): void {
            $year = AcademicYear::query()->where('is_current', true)->firstOrFail();
            $this->day('2025-10-01', ['academic_year_id' => $year->id]);
        });
        $this->expectFailure(fn () => $this->read(), ContextSnapshotUnavailable::class, 'calendar_year_mismatch');
    }

    public function test_does_not_reuse_an_ambient_transaction_snapshot(): void
    {
        DB::transaction(function (): void {
            $this->expectFailure(fn () => $this->read(), LogicException::class);
        });
        self::assertSame(0, DB::transactionLevel());
        self::assertInstanceOf(ClassTermContext::class, $this->read());
    }

    public function test_inclusive_grade_boundaries_null_bounds_and_foreign_calendar_do_not_imply_history(): void
    {
        foreach ([5, 9] as $grade) {
            $this->inSchool($this->selected->schoolId, fn () => SchoolClass::query()->whereKey($this->selected->classId)->update(['grade' => $grade]));
            self::assertSame($grade, $this->read()->facts['class']['grade']);
        }
        $this->inSchool($this->selected->schoolId, fn () => AcademicTerm::query()->whereKey($this->selected->termId)->update(['grade_from' => null, 'grade_to' => null]));
        $before = $this->read();
        $this->inSchool($this->selected->schoolId, function (): void {
            $other = SchoolClass::factory()->create(['school_id' => $this->selected->schoolId, 'academic_year_id' => $this->selected->academicYearId]);
            $this->day('2025-10-01', ['class_id' => $other->id]);
        });
        $foreign = School::factory()->create();
        $this->inSchool($foreign->id, function () use ($foreign): void {
            $year = AcademicYear::factory()->create(['school_id' => $foreign->id]);
            CalendarDay::withoutEvents(fn () => CalendarDay::factory()->create(['school_id' => $foreign->id,
                'academic_year_id' => $year->id, 'date' => '2025-10-01']));
        });
        $after = $this->read($before->revision);
        self::assertSame([], $after->facts['calendar']);
        self::assertSame('partial', $after->reportSource()['completeness']);
        self::assertNull($after->reportSource()['checkpoint']);
    }

    public function test_missing_school_deleted_class_and_term_of_another_year_fail_exact_reuse(): void
    {
        $before = $this->read();
        $this->expectFailure(fn () => $this->readSelection(new ClassTermSelection((string) Str::uuid(), $this->selected->classId,
            $this->selected->academicYearId, $this->selected->termId)), ContextSnapshotUnavailable::class, 'context_absent');
        $this->inSchool($this->selected->schoolId, function (): void {
            $year = AcademicYear::query()->where('is_current', true)->firstOrFail();
            AcademicTerm::query()->whereKey($this->selected->termId)->update(['academic_year_id' => $year->id]);
        });
        $this->expectFailure(fn () => $this->read($before->revision), ContextSnapshotUnavailable::class, 'term_absent_or_ambiguous');
        $this->inSchool($this->selected->schoolId, fn () => SchoolClass::query()->whereKey($this->selected->classId)->delete());
        $this->expectFailure(fn () => $this->read($before->revision), ContextSnapshotUnavailable::class, 'context_absent');
    }

    public function test_bounds_owner_scan_instead_of_returning_truncated_success(): void
    {
        $this->inSchool($this->selected->schoolId, function (): void {
            $rows = [];
            foreach (range(1, 1000) as $number) {
                $rows[] = ['id' => (string) Str::uuid(), 'school_id' => $this->selected->schoolId,
                    'academic_year_id' => $this->selected->academicYearId, 'term_type' => 'quarter', 'number' => $number,
                    'name' => 'Scan boundary fixture', 'starts_on' => '2025-09-01', 'ends_on' => '2025-10-31'];
            }
            AcademicTerm::query()->insert($rows);
        });
        $this->expectFailure(fn () => $this->read(), ContextSnapshotUnavailable::class, 'context_scan_limit');
        self::assertSame(0, DB::transactionLevel());
    }

    public function test_a_commit_between_reads_cannot_mix_owner_generations_and_next_reuse_fails(): void
    {
        $before = $this->read();
        config()->set('database.connections.context_writer', config('database.connections.'.config('database.default')));
        $changed = false;
        DB::listen(function (QueryExecuted $event) use (&$changed): void {
            if ($changed || $event->connectionName === 'context_writer' || ! str_contains($event->sql, 'from "org_schools"')) {
                return;
            }
            $changed = true;
            $settings = DB::selectOne('SHOW transaction_isolation');
            self::assertSame('repeatable read', $settings->transaction_isolation);
            self::assertSame('on', DB::selectOne('SHOW transaction_read_only')->transaction_read_only);
            $this->inSchool($this->selected->schoolId, function (): void {
                DB::connection('context_writer')->transaction(function (): void {
                    School::on('context_writer')->whereKey($this->selected->schoolId)->update(['name' => 'Corrected school']);
                    AcademicTerm::on('context_writer')->whereKey($this->selected->termId)->update(['name' => 'Corrected quarter']);
                    CalendarDay::withoutEvents(fn () => CalendarDay::on('context_writer')->create([
                        'id' => (string) Str::uuid(), 'school_id' => $this->selected->schoolId,
                        'academic_year_id' => $this->selected->academicYearId, 'date' => '2025-10-01', 'day_type' => 'holiday']));
                });
            });
        });
        $coherent = $this->read();
        self::assertTrue($changed);
        self::assertSame($before->revision, $coherent->revision);
        self::assertSame('Owning school', $coherent->facts['school']['name']);
        self::assertSame('First school quarter', $coherent->facts['term']['name']);
        self::assertSame([], $coherent->facts['calendar']);
        $next = $this->read();
        self::assertSame('Corrected school', $next->facts['school']['name']);
        self::assertSame('Corrected quarter', $next->facts['term']['name']);
        self::assertCount(1, $next->facts['calendar']);
        $this->expectFailure(fn () => $this->read($before->revision), ContextSnapshotUnavailable::class, 'context_changed');
    }

    private function read(?string $revision = null): ClassTermContext
    {
        return $this->readSelection($this->selected, $revision);
    }

    private function readSelection(ClassTermSelection $selection, ?string $revision = null): ClassTermContext
    {
        return $this->inSchool($selection->schoolId, fn () => app(ClassTermContextReader::class)->read($selection, $revision));
    }

    private function inSchool(string $id, callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $id), $operation);
    }

    private function day(string $date, array $attributes = []): CalendarDay
    {
        return CalendarDay::withoutEvents(fn () => CalendarDay::factory()->create([
            'school_id' => $this->selected->schoolId, 'academic_year_id' => $this->selected->academicYearId, 'date' => $date, ...$attributes]));
    }

    private function expectFailure(callable $operation, string $class, ?string $reason = null): void
    {
        try {
            $operation();
        } catch (\Throwable $failure) {
            self::assertInstanceOf($class, $failure);
            if ($reason !== null) {
                self::assertSame($reason, $failure->getMessage());
            }

            return;
        }
        self::fail('Expected snapshot refusal.');
    }
}

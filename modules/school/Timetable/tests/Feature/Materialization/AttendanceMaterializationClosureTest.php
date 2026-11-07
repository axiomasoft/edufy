<?php

declare(strict_types=1);

namespace Timetable\Tests\Feature\Materialization;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Contracts\AttendanceMaterializationClosureUnavailable;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Contracts\TimetableAttendanceMaterializationReader;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\SchoolPolicy;
use Timetable\Application\Materialization\TimetableAttendanceMaterializationEloquentReader;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

final class AttendanceMaterializationClosureTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const ACTOR = '019a0000-0000-7000-8000-000000000099';

    private ClassTermContext $context;

    private ClassSubject $subject;

    private Period $period;

    private TimetableEntry $entry;

    private string $teacherId;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        SchoolPolicy::forEverySchool();
        app()->instance(AttendanceSessionReadAdmission::class, new class implements AttendanceSessionReadAdmission
        {
            public function assertCurrent(string $actorId, ClassTermContext $context): void {}
        });

        $school = School::factory()->create(['timezone' => 'Europe/Astrakhan', 'is_active' => true]);
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): void {
            $year = AcademicYear::factory()->create([
                'school_id' => $school->id,
                'name' => '2025/2026',
                'starts_on' => '2025-09-01',
                'ends_on' => '2026-08-31',
                'is_current' => false,
            ]);
            $class = SchoolClass::factory()->create([
                'school_id' => $school->id,
                'academic_year_id' => $year->id,
                'grade' => 7,
                'is_active' => true,
            ]);
            $term = AcademicTerm::factory()->create([
                'school_id' => $school->id,
                'academic_year_id' => $year->id,
                'starts_on' => '2025-09-01',
                'ends_on' => '2025-09-14',
                'grade_from' => 5,
                'grade_to' => 9,
            ]);
            $teacher = User::factory()->create();
            $this->teacherId = $teacher->id;
            $this->subject = ClassSubject::factory()->create([
                'school_id' => $school->id,
                'class_id' => $class->id,
                'group_id' => null,
                'teacher_id' => $teacher->id,
                'discipline_id' => Discipline::factory()->create()->id,
            ]);
            $schedule = BellSchedule::factory()->create(['school_id' => $school->id]);
            $this->period = Period::factory()->create(['school_id' => $school->id, 'bell_schedule_id' => $schedule->id]);
            $this->entry = TimetableEntry::factory()->create([
                'school_id' => $school->id,
                'class_id' => $class->id,
                'group_id' => null,
                'class_subject_id' => $this->subject->id,
                'period_id' => $this->period->id,
                'room_id' => null,
                'weekday' => 1, // Mondays: 2025-09-01 and 2025-09-08
                'week_parity' => 'any',
                'valid_from' => '2025-09-01',
                'valid_to' => null,
            ]);
            $this->context = app(ClassTermContextReader::class)->read(
                new ClassTermSelection($school->id, $class->id, $year->id, $term->id),
            );
        });
    }

    public function test_evaluates_full_past_term_without_horizon_clamping_and_refuses_clamped_windows(): void
    {
        self::assertInstanceOf(
            TimetableAttendanceMaterializationEloquentReader::class,
            app(TimetableAttendanceMaterializationReader::class),
        );
        $manifest = $this->tenant(fn () => app(TimetableAttendanceMaterializationReader::class)->read($this->context, self::ACTOR));
        self::assertCount(2, $manifest->slots);
        self::assertSame(['2025-09-01', '2025-09-08'], array_map(fn ($s) => $s->date, $manifest->slots));
        self::assertSame([], $manifest->gaps);

        $this->expectException(AttendanceMaterializationClosureUnavailable::class);
        $this->expectExceptionMessage('materialization_window_clamped_or_inexact');
        $this->tenant(fn () => app(TimetableAttendanceMaterializationReader::class)->read(
            context: $this->context,
            actorId: self::ACTOR,
            windowFrom: '2025-09-02',
            windowTo: '2025-09-14',
        ));
    }

    public function test_calendar_policy_moves_cancellations_and_cross_class_streams_are_reflected_in_manifest(): void
    {
        $this->tenant(function (): void {
            // 2025-09-01 moved to Wednesday 2025-09-03
            LessonChange::factory()->create([
                'school_id' => $this->context->selection->schoolId,
                'timetable_entry_id' => $this->entry->id,
                'date' => '2025-09-01',
                'moved_to_date' => '2025-09-03',
                'change_type' => 'moved',
                'created_by' => $this->teacherId,
            ]);
            // 2025-09-08 cancelled
            LessonChange::factory()->create([
                'school_id' => $this->context->selection->schoolId,
                'timetable_entry_id' => $this->entry->id,
                'date' => '2025-09-08',
                'change_type' => 'cancelled',
                'created_by' => $this->teacherId,
            ]);
            // 2025-09-03 distance day => remote delivery mode
            CalendarDay::factory()->create([
                'school_id' => $this->context->selection->schoolId,
                'academic_year_id' => $this->context->selection->academicYearId,
                'date' => '2025-09-03',
                'day_type' => 'distance',
            ]);
            $this->context = app(ClassTermContextReader::class)->read($this->context->selection);
        });

        $manifest = $this->tenant(fn () => app(TimetableAttendanceMaterializationReader::class)->read($this->context, self::ACTOR));
        self::assertCount(2, $manifest->slots);
        self::assertSame('2025-09-03', $manifest->slots[0]->date);
        self::assertSame('2025-09-01', $manifest->slots[0]->sourceDate);
        self::assertSame('remote', $manifest->slots[0]->deliveryMode);
        self::assertSame('planned', $manifest->slots[0]->status);
        self::assertSame('2025-09-08', $manifest->slots[1]->date);
        self::assertSame('cancelled', $manifest->slots[1]->status);

        // Add an unresolved cross-class stream with odd term_relative parity
        $this->tenant(function (): void {
            $stream = ClassGroup::factory()->create([
                'school_id' => $this->context->selection->schoolId,
                'academic_year_id' => $this->context->selection->academicYearId,
                'class_id' => null,
                'kind' => 'stream',
                'is_active' => true,
            ]);
            $streamSubject = ClassSubject::factory()->create([
                'school_id' => $this->context->selection->schoolId,
                'class_id' => null,
                'group_id' => $stream->id,
                'teacher_id' => $this->teacherId,
                'discipline_id' => Discipline::factory()->create()->id,
            ]);
            TimetableEntry::factory()->create([
                'school_id' => $this->context->selection->schoolId,
                'class_id' => null,
                'group_id' => $stream->id,
                'class_subject_id' => $streamSubject->id,
                'period_id' => $this->period->id,
                'weekday' => 2,
                'week_parity' => 'odd',
                'valid_from' => '2025-09-01',
            ]);
        });

        $rel = $this->tenant(fn () => app(TimetableAttendanceMaterializationReader::class)->read(
            context: $this->context,
            actorId: self::ACTOR,
            parityRule: 'term_relative',
        ));
        self::assertContains('cross_class_group_term_relative_parity_unresolved', $rel->gaps);

        $iso = $this->tenant(fn () => app(TimetableAttendanceMaterializationReader::class)->read(
            context: $this->context,
            actorId: self::ACTOR,
            parityRule: 'iso_calendar_week',
        ));
        self::assertNotEmpty($iso->unresolvedCrossClassSlots);
        self::assertContains('cross_class_group_applicability_unqualified', $iso->gaps);
    }

    public static function scheduleMutations(): array
    {
        return [['entry_update'], ['entry_delete'], ['change_insert'], ['change_delete']];
    }

    #[DataProvider('scheduleMutations')]
    public function test_schedule_and_lesson_change_mutations_invalidate_manifest_revision(string $mutation): void
    {
        $change = $this->tenant(fn () => LessonChange::factory()->create([
            'school_id' => $this->context->selection->schoolId,
            'timetable_entry_id' => $this->entry->id,
            'date' => '2025-09-08',
            'change_type' => 'cancelled',
            'created_by' => $this->teacherId,
        ]));
        $before = $this->tenant(fn () => app(TimetableAttendanceMaterializationReader::class)->read($this->context, self::ACTOR));

        $this->tenant(function () use ($mutation, $change): void {
            match ($mutation) {
                'entry_update' => TimetableEntry::withoutTimestamps(fn () => TimetableEntry::query()->whereKey($this->entry->id)->update(['valid_to' => '2025-09-05'])),
                'entry_delete' => (function () use ($change): void {
                    LessonChange::query()->whereKey($change->id)->delete();
                    TimetableEntry::query()->whereKey($this->entry->id)->delete();
                })(),
                'change_insert' => LessonChange::factory()->create([
                    'school_id' => $this->context->selection->schoolId,
                    'timetable_entry_id' => null,
                    'class_subject_id' => $this->subject->id,
                    'period_id' => $this->period->id,
                    'date' => '2025-09-04',
                    'change_type' => 'added',
                    'created_by' => $this->teacherId,
                ]),
                'change_delete' => LessonChange::query()->whereKey($change->id)->delete(),
            };
        });

        $after = $this->tenant(fn () => app(TimetableAttendanceMaterializationReader::class)->read($this->context, self::ACTOR));
        self::assertNotSame($before->revision, $after->revision);

        $this->expectException(AttendanceMaterializationClosureUnavailable::class);
        $this->expectExceptionMessage('timetable_materialization_changed');
        $this->tenant(fn () => app(TimetableAttendanceMaterializationReader::class)->read($this->context, self::ACTOR, $before->revision));
    }

    private function tenant(callable $work): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->context->selection->schoolId), $work);
    }
}

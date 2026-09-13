<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Journal\Domain\Models\ClassSession;
use Platform\Contracts\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Domain\Models\SetDefinition;
use SchoolOrg\Contracts\ScheduleRecalculator;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Timetable\Application\Jobs\MaterializeScheduleJob;
use Timetable\Application\Materialization\BuildSessionCandidates;
use Timetable\Application\Materialization\MaterializeSchedule;
use Timetable\Contracts\ClassSessionWriter;
use Timetable\Contracts\SessionCandidate;
use Timetable\Contracts\SessionWriteResult;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
    Queue::fake();
    $this->seed(SetScopeLevelsSeeder::class);
    foreach ([['sch.materialization_horizon_days', 'int', 14, ['min' => 1, 'max' => 90]], ['sch.week_parity_rule', 'enum', 'iso_calendar_week', ['enum' => ['iso_calendar_week', 'term_relative']]]] as [$key, $type, $default, $constraints]) {
        SetDefinition::query()->firstOrCreate(['key' => $key], ['category' => 'schedule', 'value_type' => $type, 'default_value' => $default, 'constraints' => $constraints, 'scope_levels' => ['school'], 'description' => 'Настройка фикстуры материализации', 'is_active' => true]);
    }
    $this->school = School::factory()->create();
});

it('materializes a real weekday window and is byte-for-byte idempotent including timestamps', function (): void {
    $f = p33Fixtures($this->school);
    $first = p33Run($this->school, '2026-09-14', '2026-09-20');
    $before = p33Snapshot($this->school);
    $this->travel(1)->hours();
    $second = p33Run($this->school, '2026-09-14', '2026-09-20');
    expect($first->created)->toBe(1)->and($second->created)->toBe(0)->and($second->skipped)->toBe(1)
        ->and(p33Snapshot($this->school))->toBe($before);
    app(TenantContext::class)->runForSchool(schoolId: $this->school->id, operation: function () use ($f): void {
        $row = ClassSession::query()->sole();
        expect($row->date->toDateString())->toBe('2026-09-14')->and($row->planned_teacher_id)->toBe($f['teacher']->id)
            ->and($row->conducted_by)->toBeNull()->and($row->room_id)->toBe($f['room']->id);
        expect(DomainEventOutbox::query()->where('name', 'timetable.sessions.materialized')->count())->toBe(1);
    });
});

it('preserves every held and cancelled field when the input changes', function (string $status): void {
    $f = p33Fixtures($this->school);
    p33Run($this->school);
    app(TenantContext::class)->runForSchool(schoolId: $this->school->id, operation: function () use ($f, $status): void {
        ClassSession::query()->sole()->update(['status' => $status, 'topic' => 'Исторический факт', 'conducted_by' => $f['teacher']->id, 'notes' => 'Сохранить']);
        $f['entry']->update(['room_id' => null]);
    });
    $before = p33Snapshot($this->school);
    p33Run($this->school);
    expect(p33Snapshot($this->school))->toBe($before);
})->with(['held', 'cancelled']);

it('skips holiday and vacation entirely even when an added lesson is present', function (string $type): void {
    $f = p33Fixtures($this->school);
    p33School($this->school, function () use ($f, $type): void {
        CalendarDay::factory()->create(['academic_year_id' => AcademicYear::query()->sole()->id, 'school_id' => $this->school->id, 'date' => '2026-09-14', 'day_type' => $type]);
        p33Change($f, 'added', ['timetable_entry_id' => null, 'class_subject_id' => $f['subject']->id, 'period_id' => null]);
    });
    p33Run($this->school);
    expect(p33Snapshot($this->school))->toBe([]);
})->with(['holiday', 'vacation']);

it('materializes explicit cancellation as one terminal cancelled session', function (): void {
    $f = p33Fixtures($this->school);
    p33School($this->school, fn () => p33Change($f, 'cancelled'));
    $result = p33Run($this->school);
    expect($result->created)->toBe(1)->and($result->cancelled)->toBe(1);
    p33School($this->school, fn () => expect(ClassSession::query()->sole()->status)->toBe('cancelled'));
});

it('uses the moved weekday on Saturday', function (): void {
    p33Fixtures($this->school);
    p33School($this->school, fn () => CalendarDay::factory()->create(['academic_year_id' => AcademicYear::query()->sole()->id,
        'school_id' => $this->school->id, 'date' => '2026-09-19', 'day_type' => 'study_moved', 'moved_from_weekday' => 1,
    ]));
    $result = p33Run($this->school, '2026-09-19', '2026-09-19');
    expect($result->created)->toBe(1);
});

it('moves a lesson to the target date and removes an already materialized source plan', function (): void {
    $f = p33Fixtures($this->school);
    p33Run($this->school);
    p33School($this->school, fn () => p33Change($f, 'moved', ['moved_to_date' => '2026-09-16']));
    $result = p33Run($this->school, '2026-09-14', '2026-09-16');
    expect($result->created)->toBe(1)->and($result->removed)->toBe(1);
    p33School($this->school, fn () => expect(ClassSession::query()->sole()->date->toDateString())->toBe('2026-09-16'));
    // Точечный пересчёт цели тоже учитывает входящий перенос извне диапазона.
    $before = p33Snapshot($this->school);
    p33Run($this->school, '2026-09-16', '2026-09-16');
    expect(p33Snapshot($this->school))->toBe($before);
});

it('adds a lesson outside the grid with a nullable period and no duplicate on retry', function (): void {
    $f = p33Fixtures($this->school);
    p33School($this->school, fn () => p33Change($f, 'added', ['date' => '2026-09-20', 'timetable_entry_id' => null, 'class_subject_id' => $f['subject']->id, 'period_id' => null]));
    expect(p33Run($this->school, '2026-09-20', '2026-09-20')->created)->toBe(1);
    expect(p33Run($this->school, '2026-09-20', '2026-09-20')->skipped)->toBe(1);
    p33School($this->school, fn () => expect(ClassSession::query()->sole()->period_id)->toBeNull());
});

it('applies replacement teacher and room while leaving conducted_by empty', function (): void {
    $f = p33Fixtures($this->school);
    $substitute = User::factory()->create();
    $room = p33School($this->school, fn () => Room::factory()->create(['school_id' => $this->school->id]));
    p33School($this->school, function () use ($f, $substitute, $room): void {
        p33Change($f, 'substituted', ['substitute_teacher_id' => $substitute->id]);
        p33Change($f, 'room_changed', ['room_id' => $room->id]);
    });
    p33Run($this->school);
    p33School($this->school, function () use ($substitute, $room): void {
        $row = ClassSession::query()->sole();
        expect($row->planned_teacher_id)->toBe($substitute->id)->and($row->room_id)->toBe($room->id)->and($row->conducted_by)->toBeNull();
    });
});

it('applies class or grade scoped exceptions without cancelling another audience', function (bool $classScope): void {
    $a = p33Fixtures($this->school, grade: 5);
    p33Fixtures($this->school, grade: 6);
    p33School($this->school, fn () => CalendarDay::factory()->create(['academic_year_id' => AcademicYear::query()->sole()->id,
        'school_id' => $this->school->id, 'date' => '2026-09-14', 'day_type' => 'holiday',
        'class_id' => $classScope ? $a['class']->id : null, 'grade' => $classScope ? null : 5,
    ]));
    expect(p33Run($this->school)->created)->toBe(1);
    p33School($this->school, fn () => expect(ClassSession::query()->sole()->class_id)->not->toBe($a['class']->id));
})->with([true, false]);

it('materializes remote sessions for quarantine or distance and leaves exam unchanged', function (string $type, string $mode): void {
    p33Fixtures($this->school);
    p33School($this->school, fn () => CalendarDay::factory()->create(['academic_year_id' => AcademicYear::query()->sole()->id, 'school_id' => $this->school->id, 'date' => '2026-09-14', 'day_type' => $type]));
    p33Run($this->school);
    p33School($this->school, fn () => expect(ClassSession::query()->sole()->delivery_mode)->toBe($mode));
})->with([['quarantine', 'remote'], ['distance', 'remote'], ['exam', 'onsite']]);

it('removes only planned rows when a holiday is introduced after materialization', function (): void {
    p33Fixtures($this->school);
    p33Run($this->school);
    p33School($this->school, fn () => CalendarDay::factory()->create(['academic_year_id' => AcademicYear::query()->sole()->id, 'school_id' => $this->school->id, 'date' => '2026-09-14', 'day_type' => 'holiday']));
    expect(p33Run($this->school)->removed)->toBe(1)->and(p33Snapshot($this->school))->toBe([]);
});

it('rolls sessions and outbox back together in an outer transaction', function (): void {
    p33Fixtures($this->school);
    try {
        DB::transaction(function (): void {
            p33Run($this->school);
            p33School($this->school, fn () => expect(DomainEventOutbox::query()->where('name', 'timetable.sessions.materialized')->count())->toBe(1));
            throw new RuntimeException('rollback-probe');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('rollback-probe');
    }
    expect(p33Snapshot($this->school))->toBe([]);
    p33School($this->school, fn () => expect(DomainEventOutbox::query()->where('name', 'timetable.sessions.materialized')->count())->toBe(0));
});

it('keeps A and B isolated through reads writes and one reused job worker', function (): void {
    $schoolB = School::factory()->create();
    $a = p33Fixtures($this->school);
    p33Fixtures($schoolB);
    $materializer = app(MaterializeSchedule::class);
    $tenant = app(TenantContext::class);
    (new MaterializeScheduleJob(schoolId: $this->school->id, from: '2026-09-14', to: '2026-09-14'))->handle(materializer: $materializer, tenant: $tenant);
    expect(fn () => ClassSession::query()->get())->toThrow(LogicException::class);
    (new MaterializeScheduleJob(schoolId: $schoolB->id, from: '2026-09-14', to: '2026-09-14'))->handle(materializer: $materializer, tenant: $tenant);
    p33School($this->school, function () use ($a, $schoolB): void {
        expect(ClassSession::query()->sole()->class_subject_id)->toBe($a['subject']->id);
        expect(fn () => DB::transaction(fn () => app(ClassSessionWriter::class)->synchronize(schoolId: $schoolB->id, date: '2026-09-14', candidates: [])))->toThrow(LogicException::class);
    });
});

it('resolves term-relative parity for the audience grade and fails closed for a stream without a grade', function (): void {
    $f = p33Fixtures($this->school, grade: 5);
    p33School($this->school, function () use ($f): void {
        AcademicTerm::factory()->create(['school_id' => $this->school->id, 'academic_year_id' => $f['year']->id,
            'grade_from' => 5, 'grade_to' => 5, 'starts_on' => '2026-09-01', 'ends_on' => '2026-10-31']);
        $f['entry']->update(['week_parity' => 'odd']);
    });
    $window = app(BuildSessionCandidates::class);
    p33School($this->school, fn () => expect($window->forDate(date: '2026-09-14', parityRule: 'term_relative'))->toHaveCount(1));
    p33Fixtures($this->school, stream: true);
    p33School($this->school, fn () => expect(fn () => $window->forDate(date: '2026-09-14', parityRule: 'term_relative'))->toThrow(LogicException::class, 'H.9'));
});

it('materializes a stream with class XOR group under ISO parity', function (): void {
    $f = p33Fixtures($this->school, stream: true);
    p33Run($this->school);
    p33School($this->school, function () use ($f): void {
        $row = ClassSession::query()->sole();
        expect($row->class_id)->toBeNull()->and($row->group_id)->toBe($f['group']->id);
        expect(ClassSession::factory()->create(['school_id' => $this->school->id, 'class_subject_id' => $f['subject']->id, 'class_id' => null,
            'group_id' => $f['group']->id, 'date' => '2026-09-15'])->fresh()->date->toDateString())->toBe('2026-09-15');
    });
});

it('uses the school timezone and clamps a targeted range to the configured horizon', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 00:30:00', 'UTC'));
    $this->school->update(['timezone' => 'America/Los_Angeles']);
    p33Fixtures($this->school, weekday: 7);
    expect(p33Run($this->school, '2026-09-12', '2026-12-31')->created)->toBe(3);
    p33School($this->school, fn () => expect(ClassSession::query()->orderBy('date')->pluck('date')->map(fn ($date) => $date->toDateString())->all())->toBe(['2026-09-13', '2026-09-20', '2026-09-27']));
});

it('rejects foreign rooms and slot references in the write port', function (): void {
    $a = p33Fixtures($this->school);
    $b = p33Fixtures(School::factory()->create());
    p33School($this->school, function () use ($a, $b): void {
        $candidate = new SessionCandidate(classSubjectId: $a['subject']->id, classId: $a['class']->id, groupId: null,
            timetableEntryId: $a['entry']->id, periodId: $b['period']->id, plannedTeacherId: null, roomId: null);
        expect(fn () => DB::transaction(fn () => app(ClassSessionWriter::class)->synchronize(schoolId: $this->school->id, date: '2026-09-14', candidates: [$candidate])))->toThrow(LogicException::class);
    });
});

it('applies parent class exceptions to a subgroup and skips inactive groups', function (): void {
    $f = p33Fixtures($this->school);
    p33School($this->school, function () use ($f): void {
        $f['group']->update(['kind' => 'language']);
        $f['subject']->update(['class_id' => null, 'group_id' => $f['group']->id]);
        $f['entry']->update(['class_id' => null, 'group_id' => $f['group']->id]);
        CalendarDay::factory()->create(['academic_year_id' => $f['year']->id, 'school_id' => $this->school->id,
            'date' => '2026-09-14', 'day_type' => 'distance', 'class_id' => $f['class']->id]);
    });
    p33Run($this->school);
    p33School($this->school, function () use ($f): void {
        expect(ClassSession::query()->sole()->delivery_mode)->toBe('remote');
        $f['group']->update(['is_active' => false]);
    });
    expect(p33Run($this->school)->removed)->toBe(1);
});

it('dispatches a moved target when its source calendar is recalculated', function (): void {
    $f = p33Fixtures($this->school);
    p33School($this->school, fn () => p33Change($f, 'moved', ['moved_to_date' => '2026-09-16']));
    Queue::fake();
    app(ScheduleRecalculator::class)->recalculate(schoolId: $this->school->id, from: '2026-09-14', to: '2026-09-14');
    Queue::assertPushed(MaterializeScheduleJob::class, fn ($job): bool => $job->schoolId === $this->school->id && $job->from === '2026-09-16' && $job->to === '2026-09-16');
});

it('removes only a stale plan when entry validity is shortened', function (): void {
    $f = p33Fixtures($this->school);
    p33Run($this->school);
    p33School($this->school, fn () => $f['entry']->update(['valid_to' => '2026-09-13']));
    expect(p33Run($this->school)->removed)->toBe(1)->and(p33Snapshot($this->school))->toBe([]);
});

function p33School(School $school, callable $operation): mixed
{
    return app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: $operation);
}

function p33Run(School $school, string $from = '2026-09-14', string $to = '2026-09-14'): SessionWriteResult
{
    return app(MaterializeSchedule::class)->execute(schoolId: $school->id, from: $from, to: $to);
}

function p33Snapshot(School $school): array
{
    return p33School($school, fn () => ClassSession::query()->orderBy('id')->get()->map(fn ($row) => $row->getAttributes())->all());
}

function p33Fixtures(School $school, int $grade = 5, bool $stream = false, int $weekday = 1): array
{
    return p33School($school, function () use ($school, $grade, $stream, $weekday): array {
        $year = AcademicYear::query()->first() ?? AcademicYear::factory()->create(['school_id' => $school->id]);
        $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'grade' => $grade, 'name' => $grade.'-'.bin2hex(random_bytes(3))]);
        $group = ClassGroup::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'class_id' => $stream ? null : $class->id, 'kind' => 'stream']);
        $teacher = User::factory()->create();
        $subject = ClassSubject::factory()->create(['school_id' => $school->id, 'class_id' => $stream ? null : $class->id,
            'group_id' => $stream ? $group->id : null, 'teacher_id' => $teacher->id, 'discipline_id' => Discipline::factory()->create()->id]);
        $schedule = BellSchedule::factory()->create(['school_id' => $school->id]);
        $period = Period::factory()->create(['school_id' => $school->id, 'bell_schedule_id' => $schedule->id]);
        $room = Room::factory()->create(['school_id' => $school->id]);
        $entry = TimetableEntry::factory()->create(['school_id' => $school->id, 'class_id' => $subject->class_id, 'group_id' => $subject->group_id,
            'class_subject_id' => $subject->id, 'period_id' => $period->id, 'room_id' => $room->id, 'weekday' => $weekday, 'valid_from' => '2026-09-01']);

        return compact('school', 'year', 'class', 'group', 'teacher', 'subject', 'schedule', 'period', 'room', 'entry');
    });
}

function p33Change(array $f, string $type, array $attributes = []): LessonChange
{
    return LessonChange::factory()->create(array_replace(['school_id' => $f['school']->id, 'timetable_entry_id' => $f['entry']->id,
        'date' => '2026-09-14', 'change_type' => $type, 'created_by' => $f['teacher']->id], $attributes));
}

<?php

declare(strict_types=1);

use Contingent\Contracts\JournalStudentReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Journal\Application\Ports\Identity\AccountReader;
use Journal\Contracts\StudentLessonReadState;
use Journal\Domain\Models\ClassSession;
use Journal\Infrastructure\StudentLessonReader;
use SchoolOrg\Contracts\JournalSubjectReader;
use SchoolOrg\Contracts\SchoolData;
use SchoolOrg\Contracts\SchoolReader;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use Timetable\Contracts\LessonPeriodRequest;
use Timetable\Contracts\LessonWindowData;
use Timetable\Contracts\LessonWindowReader;
use Timetable\Contracts\LessonWindowReadResult;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\Period;

uses(RefreshDatabase::class);

function lessonSchool(string $id = '00000000-0000-4000-8000-000000000001', string $timezone = 'Europe/Volgograd'): SchoolData
{
    return new SchoolData(id: $id, timezone: $timezone, isActive: true);
}

afterEach(function (): void {
    Mockery::close();
});

it('binds the scoped student lesson reader to the Journal owner implementation', function (): void {
    expect($this->app->make(Journal\Contracts\StudentLessonReader::class))->toBeInstanceOf(StudentLessonReader::class);
});

it('returns an explicit complete empty result only after school, enrollment and timetable reads succeed', function (): void {
    $schoolId = '00000000-0000-4000-8000-000000000001';
    $studentId = '00000000-0000-4000-8000-000000000002';
    $startsAt = new DateTimeImmutable('2026-09-08T15:00:00+03:00');
    $endsAt = new DateTimeImmutable('2026-09-08T16:00:00+03:00');
    $tenant = Mockery::mock(TenantContext::class);
    $tenant->shouldReceive('key')->andReturn(new TenantKey('school', $schoolId));
    $tenant->shouldReceive('isPlatform')->andReturnFalse();
    $this->app->instance(TenantContext::class, $tenant);
    $accounts = Mockery::mock(AccountReader::class);
    $accounts->shouldReceive('notificationRecipientIds')->once()->andReturn([$studentId]);
    $students = Mockery::mock(JournalStudentReader::class);
    $students->shouldReceive('enrolledAmong')->once()->andReturn([$studentId]);
    $subjects = Mockery::mock(JournalSubjectReader::class);
    $schools = Mockery::mock(SchoolReader::class);
    $schools->shouldReceive('get')->once()->andReturn(lessonSchool());
    $windows = Mockery::mock(LessonWindowReader::class);
    $windows->shouldReceive('effectiveForInterval')->once()->andReturn(new LessonWindowReadResult(complete: true, lessons: []));

    $result = (new StudentLessonReader($tenant, $accounts, $students, $subjects, $schools, $windows))->forInterval($schoolId, [$studentId], $startsAt, $endsAt);

    expect($result[$studentId]->state)->toBe(StudentLessonReadState::Complete)
        ->and($result[$studentId]->lessons)->toBe([])
        ->and($result[$studentId]->reason)->toBeNull();
});

it('rejects a foreign school before attempting owner reads', function (): void {
    $tenant = Mockery::mock(TenantContext::class);
    $tenant->shouldReceive('isPlatform')->once()->andReturnFalse();
    $tenant->shouldReceive('key')->once()->andReturn(new TenantKey('school', '00000000-0000-4000-8000-000000000099'));
    $reader = new StudentLessonReader(
        $tenant,
        Mockery::mock(AccountReader::class),
        Mockery::mock(JournalStudentReader::class),
        Mockery::mock(JournalSubjectReader::class),
        Mockery::mock(SchoolReader::class),
        Mockery::mock(LessonWindowReader::class),
    );

    expect(fn (): array => $reader->forInterval(
        '00000000-0000-4000-8000-000000000001',
        ['00000000-0000-4000-8000-000000000002'],
        new DateTimeImmutable('2026-09-08T15:00:00+03:00'),
        new DateTimeImmutable('2026-09-08T16:00:00+03:00'),
    ))->toThrow(LogicException::class);
});

it('rejects platform context before attempting owner reads even when a school id is supplied', function (): void {
    $schoolId = '00000000-0000-4000-8000-000000000001';
    $tenant = Mockery::mock(TenantContext::class);
    $tenant->shouldReceive('isPlatform')->once()->andReturnTrue();
    $tenant->shouldNotReceive('key');
    $reader = new StudentLessonReader(
        $tenant,
        Mockery::mock(AccountReader::class),
        Mockery::mock(JournalStudentReader::class),
        Mockery::mock(JournalSubjectReader::class),
        Mockery::mock(SchoolReader::class),
        Mockery::mock(LessonWindowReader::class),
    );

    expect(fn (): array => $reader->forInterval(
        $schoolId,
        ['00000000-0000-4000-8000-000000000002'],
        new DateTimeImmutable('2026-09-08T15:00:00+03:00'),
        new DateTimeImmutable('2026-09-08T16:00:00+03:00'),
    ))->toThrow(LogicException::class);
});

it('returns the effective lesson for an enrolled student and preserves an exact non-overlap', function (): void {
    $schoolId = '00000000-0000-4000-8000-000000000001';
    $studentId = '00000000-0000-4000-8000-000000000002';
    $startsAt = new DateTimeImmutable('2026-09-08T15:00:00+03:00');
    $endsAt = new DateTimeImmutable('2026-09-08T16:00:00+03:00');
    $tenant = Mockery::mock(TenantContext::class);
    $tenant->shouldReceive('key')->andReturn(new TenantKey('school', $schoolId));
    $tenant->shouldReceive('isPlatform')->andReturnFalse();
    $this->app->instance(TenantContext::class, $tenant);
    $accounts = Mockery::mock(AccountReader::class);
    $accounts->shouldReceive('notificationRecipientIds')->andReturn([$studentId]);
    $students = Mockery::mock(JournalStudentReader::class);
    $students->shouldReceive('enrolledAmong')->twice()->andReturn([$studentId]);
    $schools = Mockery::mock(SchoolReader::class);
    $schools->shouldReceive('get')->andReturn(lessonSchool());
    $windows = Mockery::mock(LessonWindowReader::class);
    $windows->shouldReceive('effectiveForInterval')->andReturn(new LessonWindowReadResult(complete: true, lessons: [new LessonWindowData(
        classSubjectId: '00000000-0000-4000-8000-000000000003', date: '2026-09-08', periodId: null,
        classId: '00000000-0000-4000-8000-000000000004', groupId: null, status: 'planned',
        startsAt: new DateTimeImmutable('2026-09-08T16:00:00+03:00'), endsAt: new DateTimeImmutable('2026-09-08T17:00:00+03:00'),
    )]));

    $result = (new StudentLessonReader($tenant, $accounts, $students, Mockery::mock(JournalSubjectReader::class), $schools, $windows))->forInterval($schoolId, [$studentId], $startsAt, $endsAt);

    expect($result[$studentId]->state)->toBe(StudentLessonReadState::Complete)
        ->and($result[$studentId]->lessons)->toHaveCount(1)
        ->and($result[$studentId]->lessons[0]->startsAt)->toEqual(new DateTimeImmutable('2026-09-08T16:00:00+03:00'));
});

it('keeps a held lesson that has no current planned candidate', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create(['timezone' => 'Europe/Volgograd']);
    $student = User::factory()->create();

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $student, $tenant): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);
        $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
        $subject = ClassSubject::factory()->create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'group_id' => null,
            'discipline_id' => Discipline::factory(),
        ]);
        $bellSchedule = BellSchedule::factory()->create(['school_id' => $school->id]);
        $period = Period::factory()->create(['school_id' => $school->id, 'bell_schedule_id' => $bellSchedule->id, 'starts_at' => '15:00:00', 'ends_at' => '16:00:00']);
        $session = ClassSession::factory()->create([
            'school_id' => $school->id,
            'class_subject_id' => $subject->id,
            'class_id' => $class->id,
            'group_id' => null,
            'date' => '2026-09-08',
            'period_id' => $period->id,
            'status' => 'held',
        ]);
        $accounts = Mockery::mock(AccountReader::class);
        $accounts->shouldReceive('notificationRecipientIds')->once()->with([$student->id])->andReturn([$student->id]);
        $students = Mockery::mock(JournalStudentReader::class);
        $students->shouldReceive('enrolledAmong')->twice()->andReturn([$student->id]);
        $schools = Mockery::mock(SchoolReader::class);
        $schools->shouldReceive('get')->once()->with($school->id)->andReturn(lessonSchool(id: $school->id));
        $windows = Mockery::mock(LessonWindowReader::class);
        $windows->shouldReceive('effectiveForInterval')->once()->andReturn(new LessonWindowReadResult(complete: true, lessons: []));
        $windows->shouldReceive('periodWindows')->once()->with($school->id, Mockery::on(function (array $requests) use ($period): bool {
            return count($requests) === 1 && $requests[0] instanceof LessonPeriodRequest && $requests[0]->periodId === $period->id && $requests[0]->date === '2026-09-08';
        }))->andReturn(new LessonWindowReadResult(complete: true, lessons: [new LessonWindowData(
            classSubjectId: null,
            date: '2026-09-08',
            periodId: $period->id,
            classId: null,
            groupId: null,
            status: 'planned',
            startsAt: new DateTimeImmutable('2026-09-08T15:00:00+03:00'),
            endsAt: new DateTimeImmutable('2026-09-08T16:00:00+03:00'),
        )]));

        $result = (new StudentLessonReader($tenant, $accounts, $students, Mockery::mock(JournalSubjectReader::class), $schools, $windows))->forInterval(
            $school->id,
            [$student->id],
            new DateTimeImmutable('2026-09-08T14:30:00+03:00'),
            new DateTimeImmutable('2026-09-08T16:30:00+03:00'),
        );

        expect($result[$student->id]->state)->toBe(StudentLessonReadState::Complete)
            ->and($result[$student->id]->lessons)->toHaveCount(1)
            ->and($result[$student->id]->lessons[0]->sessionId)->toBe($session->id);
    });
});

it('returns not applicable when the student is never enrolled in the club school on the interval', function (): void {
    $schoolId = '00000000-0000-4000-8000-000000000001';
    $studentId = '00000000-0000-4000-8000-000000000002';
    $startsAt = new DateTimeImmutable('2026-09-08T15:00:00+03:00');
    $endsAt = new DateTimeImmutable('2026-09-08T16:00:00+03:00');
    $tenant = Mockery::mock(TenantContext::class);
    $tenant->shouldReceive('key')->andReturn(new TenantKey('school', $schoolId));
    $tenant->shouldReceive('isPlatform')->andReturnFalse();
    $this->app->instance(TenantContext::class, $tenant);
    $accounts = Mockery::mock(AccountReader::class);
    $accounts->shouldReceive('notificationRecipientIds')->once()->andReturn([$studentId]);
    $students = Mockery::mock(JournalStudentReader::class);
    $students->shouldReceive('enrolledAmong')->andReturn([]);
    $schools = Mockery::mock(SchoolReader::class);
    $schools->shouldReceive('get')->once()->andReturn(lessonSchool());
    $windows = Mockery::mock(LessonWindowReader::class);
    $windows->shouldReceive('effectiveForInterval')->once()->andReturn(new LessonWindowReadResult(complete: true, lessons: []));

    $result = (new StudentLessonReader($tenant, $accounts, $students, Mockery::mock(JournalSubjectReader::class), $schools, $windows))
        ->forInterval($schoolId, [$studentId], $startsAt, $endsAt);

    expect($result[$studentId]->state)->toBe(StudentLessonReadState::NotApplicable)
        ->and($result[$studentId]->reason)->toBe('no_enrollment_in_club_school');
});

it('returns unavailable when enrollment coverage is incomplete across the interval', function (): void {
    $schoolId = '00000000-0000-4000-8000-000000000001';
    $studentId = '00000000-0000-4000-8000-000000000002';
    $startsAt = new DateTimeImmutable('2026-09-08T15:00:00+03:00');
    $endsAt = new DateTimeImmutable('2026-09-09T16:00:00+03:00');
    $tenant = Mockery::mock(TenantContext::class);
    $tenant->shouldReceive('key')->andReturn(new TenantKey('school', $schoolId));
    $tenant->shouldReceive('isPlatform')->andReturnFalse();
    $this->app->instance(TenantContext::class, $tenant);
    $accounts = Mockery::mock(AccountReader::class);
    $accounts->shouldReceive('notificationRecipientIds')->once()->andReturn([$studentId]);
    $students = Mockery::mock(JournalStudentReader::class);
    $students->shouldReceive('enrolledAmong')->with([$studentId], '2026-09-08')->andReturn([$studentId]);
    $students->shouldReceive('enrolledAmong')->with([$studentId], '2026-09-09')->andReturn([]);
    $schools = Mockery::mock(SchoolReader::class);
    $schools->shouldReceive('get')->once()->andReturn(lessonSchool());
    $windows = Mockery::mock(LessonWindowReader::class);
    $windows->shouldReceive('effectiveForInterval')->once()->andReturn(new LessonWindowReadResult(complete: true, lessons: []));

    $result = (new StudentLessonReader($tenant, $accounts, $students, Mockery::mock(JournalSubjectReader::class), $schools, $windows))
        ->forInterval($schoolId, [$studentId], $startsAt, $endsAt);

    expect($result[$studentId]->state)->toBe(StudentLessonReadState::Unavailable)
        ->and($result[$studentId]->reason)->toBe('incomplete_membership');
});

it('does not leak scoped reader state across school contexts in one worker', function (): void {
    $tenant = app(TenantContext::class);
    $schoolA = School::factory()->create(['timezone' => 'Europe/Volgograd']);
    $schoolB = School::factory()->create(['timezone' => 'Europe/Volgograd']);

    $tenant->runFor(new TenantKey('school', $schoolA->id), fn (): Journal\Contracts\StudentLessonReader => app(Journal\Contracts\StudentLessonReader::class));
    $tenant->runFor(new TenantKey('school', $schoolB->id), fn (): Journal\Contracts\StudentLessonReader => app(Journal\Contracts\StudentLessonReader::class));
    $restored = $tenant->runFor(new TenantKey('school', $schoolA->id), fn (): string => app(TenantContext::class)->key()->storedId() ?? '');

    expect($restored)->toBe($schoolA->id);
});

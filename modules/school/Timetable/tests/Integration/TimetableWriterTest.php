<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\SchoolPolicy;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

// C1.1: Timetable materializes through the Journal session writer of the same school service, so this file runs
// in the whole-app integration suite (tests/Integration), not in the Timetable-only application closure.
uses(RefreshDatabase::class);

require_once dirname(__DIR__).'/Feature/TimetableWriterTestAdapter.php';

beforeEach(function (): void {
    SchoolPolicy::forEverySchool();
});

it('writes entries for two bell schedules of one school', function (): void {
    $school = School::factory()->create();

    app(TenantContext::class)->runFor(new TenantKey('school', timetableKey($school)), function () use ($school): void {
        $fixtures = timetableFixtures(school: $school);
        $secondSchedule = BellSchedule::factory()->create([
            'school_id' => timetableKey($school),
            'name' => 'Saturday',
        ]);
        $secondPeriod = Period::factory()->create([
            'school_id' => timetableKey($school),
            'bell_schedule_id' => timetableKey($secondSchedule),
            'number' => 1,
            'starts_at' => '10:00:00',
            'ends_at' => '10:45:00',
        ]);
        $writer = timetableWriter();

        $first = $writer->createEntry(attributes: timetableEntryAttributes(
            fixtures: $fixtures,
            period: $fixtures['period'],
        ));
        $second = $writer->createEntry(attributes: timetableEntryAttributes(
            fixtures: $fixtures,
            period: $secondPeriod,
            weekday: 2,
        ));

        expect($first->period_id)->toBe(timetableKey($fixtures['period']))
            ->and($second->period_id)->toBe(timetableKey($secondPeriod));
    });
});

it('rejects a period whose denormalized school differs from its bell schedule', function (): void {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $schedule = app(TenantContext::class)->runFor(new TenantKey('school', timetableKey($schoolA)), fn (): BellSchedule => BellSchedule::factory()->create([
        'school_id' => timetableKey($schoolA),
    ]));

    app(TenantContext::class)->runFor(new TenantKey('school', timetableKey($schoolB)), function () use ($schoolB, $schedule): void {
        expect(fn () => Period::factory()->create([
            'school_id' => timetableKey($schoolB),
            'bell_schedule_id' => timetableKey($schedule),
        ]))->toThrow(LogicException::class);
    });
});

it('evaluates retroactive edits in the school timezone', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-13 00:30:00', 'UTC'));
    $school = School::factory()->create(['timezone' => 'America/Los_Angeles']);

    try {
        app(TenantContext::class)->runFor(new TenantKey('school', timetableKey($school)), function () use ($school): void {
            $fixtures = timetableFixtures(school: $school);
            $writer = timetableWriter();

            $todayInSchool = $writer->createEntry(attributes: timetableEntryAttributes(
                fixtures: $fixtures,
                period: $fixtures['period'],
                validFrom: '2026-09-12',
            ));

            expect($todayInSchool)->toBeInstanceOf(TimetableEntry::class)
                ->and(fn () => $writer->createEntry(attributes: timetableEntryAttributes(
                    fixtures: $fixtures,
                    period: $fixtures['period'],
                    weekday: 2,
                    validFrom: '2026-09-11',
                )))->toThrow(ValidationException::class);
        });
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('marks a long substitution clone and rejects a short clone', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-13 12:00:00', 'Europe/Moscow'));
    $school = School::factory()->create();
    $originalTeacher = User::factory()->create();
    $substitute = User::factory()->create();

    try {
        app(TenantContext::class)->runFor(new TenantKey('school', timetableKey($school)), function () use ($school, $originalTeacher, $substitute): void {
            $fixtures = timetableFixtures(school: $school, teacherId: timetableKey($originalTeacher));
            $writer = timetableWriter();
            $entry = $writer->createEntry(attributes: timetableEntryAttributes(
                fixtures: $fixtures,
                period: $fixtures['period'],
                teacherId: timetableKey($originalTeacher),
            ));

            $clone = $writer->cloneForSubstitution(
                entry: $entry,
                teacherId: timetableKey($substitute),
                reason: 'Medical leave',
                validFrom: CarbonImmutable::parse('2026-09-17'),
                validTo: CarbonImmutable::parse('2026-09-21'),
            );

            expect($clone->substitution_for_teacher_id)->toBe(timetableKey($originalTeacher))
                ->and($clone->substitution_reason)->toBe('Medical leave')
                ->and($entry->fresh()->valid_to?->toDateString())->toBe('2026-09-16')
                ->and(fn () => $writer->cloneForSubstitution(
                    entry: $clone,
                    teacherId: timetableKey($originalTeacher),
                    reason: 'One lesson',
                    validFrom: CarbonImmutable::parse('2026-09-22'),
                    validTo: CarbonImmutable::parse('2026-09-22'),
                ))->toThrow(ValidationException::class);
        });
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('allows a future substitution for an already active grid entry', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-15 12:00:00', 'Europe/Moscow'));
    $school = School::factory()->create();
    $originalTeacher = User::factory()->create();
    $substitute = User::factory()->create();

    try {
        app(TenantContext::class)->runFor(new TenantKey('school', timetableKey($school)), function () use ($school, $originalTeacher, $substitute): void {
            $fixtures = timetableFixtures(school: $school, teacherId: timetableKey($originalTeacher));
            $writer = timetableWriter();
            $entry = TimetableEntry::factory()->create(array_replace(
                timetableEntryAttributes(fixtures: $fixtures, period: $fixtures['period'], teacherId: timetableKey($originalTeacher)),
                ['valid_from' => '2026-09-01'],
            ));

            $clone = $writer->cloneForSubstitution(
                entry: $entry,
                teacherId: timetableKey($substitute),
                reason: 'Medical leave',
                validFrom: CarbonImmutable::parse('2026-09-17'),
                validTo: CarbonImmutable::parse('2026-09-21'),
            );

            expect($entry->fresh()->valid_to?->toDateString())->toBe('2026-09-16')
                ->and($clone->valid_from->toDateString())->toBe('2026-09-17');
        });
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('rolls back closing the original grid entry when the substitution conflicts', function (): void {
    $school = School::factory()->create();
    $originalTeacher = User::factory()->create();
    $substitute = User::factory()->create();

    app(TenantContext::class)->runFor(new TenantKey('school', timetableKey($school)), function () use ($school, $originalTeacher, $substitute): void {
        $first = timetableFixtures(school: $school, teacherId: timetableKey($originalTeacher));
        $writer = timetableWriter();
        $entry = $writer->createEntry(attributes: timetableEntryAttributes(
            fixtures: $first,
            period: $first['period'],
            teacherId: timetableKey($originalTeacher),
        ));
        $secondClass = SchoolClass::factory()->create([
            'school_id' => timetableKey($school),
            'academic_year_id' => timetableKey(AcademicYear::query()->sole()),
            'name' => '6-conflict',
            'grade' => 6,
        ]);
        $secondSubject = ClassSubject::factory()->create([
            'school_id' => timetableKey($school),
            'class_id' => timetableKey($secondClass),
            'group_id' => null,
            'discipline_id' => timetableKey(Discipline::factory()->create()),
            'teacher_id' => timetableKey($substitute),
        ]);
        $writer->createEntry(attributes: array_replace(
            timetableEntryAttributes(fixtures: $first, period: $first['period'], teacherId: timetableKey($substitute)),
            [
                'class_id' => timetableKey($secondClass),
                'class_subject_id' => timetableKey($secondSubject),
                'room_id' => timetableKey(Room::factory()->create(['school_id' => timetableKey($school)])),
            ],
        ));

        expect(fn () => $writer->cloneForSubstitution(
            entry: $entry,
            teacherId: timetableKey($substitute),
            reason: 'Medical leave',
            validFrom: CarbonImmutable::parse(now($school->timezone)->addDays(2)),
            validTo: CarbonImmutable::parse(now($school->timezone)->addDays(6)),
        ))->toThrow(ValidationException::class);

        expect($entry->fresh()->valid_to)->toBeNull();
    });
});

it('supports a stream recipient and lets PostgreSQL reject an invalid audience pair', function (): void {
    $school = School::factory()->create();

    app(TenantContext::class)->runFor(new TenantKey('school', timetableKey($school)), function () use ($school): void {
        $fixtures = timetableFixtures(school: $school, stream: true);
        $writer = timetableWriter();
        $entry = $writer->createEntry(attributes: timetableEntryAttributes(
            fixtures: $fixtures,
            period: $fixtures['period'],
        ));

        expect($entry->class_id)->toBeNull()
            ->and($entry->group_id)->toBe(timetableKey($fixtures['group']));

        $invalidAttributes = array_replace(timetableEntryAttributes(
            fixtures: $fixtures,
            period: $fixtures['period'],
            weekday: 2,
        ), [
            'id' => (string) Str::uuid7(),
            'class_id' => timetableKey($fixtures['class']),
        ]);

        expect(fn () => TimetableEntry::withoutEvents(fn () => TimetableEntry::query()->create(
            attributes: $invalidAttributes,
        )))->toThrow(QueryException::class);
    });
});

it('keeps bell schedules and periods tenant-scoped', function (): void {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $fixturesA = timetableFixtures(school: $schoolA);
    $fixturesB = timetableFixtures(school: $schoolB);

    app(TenantContext::class)->runFor(new TenantKey('school', timetableKey($schoolA)), function () use ($fixturesA, $fixturesB): void {
        expect(BellSchedule::query()->pluck('id')->all())->toBe([timetableKey($fixturesA['schedule'])])
            ->and(Period::query()->pluck('id')->all())->toBe([timetableKey($fixturesA['period'])])
            ->and(BellSchedule::query()->find(timetableKey($fixturesB['schedule'])))->toBeNull()
            ->and(Period::query()->find(timetableKey($fixturesB['period'])))->toBeNull();
    });
});

/**
 * @return array{school: School, class: SchoolClass, group: ClassGroup, period: Period, room: Room, schedule: BellSchedule, subject: ClassSubject}
 */
function timetableFixtures(School $school, ?string $teacherId = null, bool $stream = false): array
{
    return app(TenantContext::class)->runFor(new TenantKey('school', timetableKey($school)), function () use ($school, $teacherId, $stream): array {
        $year = AcademicYear::factory()->create(['school_id' => timetableKey($school)]);
        $class = SchoolClass::factory()->create([
            'school_id' => timetableKey($school),
            'academic_year_id' => timetableKey($year),
        ]);
        $group = ClassGroup::factory()->create([
            'school_id' => timetableKey($school),
            'academic_year_id' => timetableKey($year),
            'class_id' => $stream ? null : timetableKey($class),
            'kind' => $stream ? 'stream' : null,
        ]);
        $subject = ClassSubject::factory()->create([
            'school_id' => timetableKey($school),
            'class_id' => $stream ? null : timetableKey($class),
            'group_id' => $stream ? timetableKey($group) : null,
            'discipline_id' => timetableKey(Discipline::factory()->create()),
            'teacher_id' => $teacherId,
        ]);
        $schedule = BellSchedule::factory()->create(['school_id' => timetableKey($school)]);
        $period = Period::factory()->create([
            'school_id' => timetableKey($school),
            'bell_schedule_id' => timetableKey($schedule),
        ]);
        $room = Room::factory()->create(['school_id' => timetableKey($school)]);

        return compact('school', 'class', 'group', 'period', 'room', 'schedule', 'subject');
    });
}

/**
 * @param  array{school: School, class: SchoolClass, group: ClassGroup, period: Period, room: Room, schedule: BellSchedule, subject: ClassSubject}  $fixtures
 * @return array<string, mixed>
 */
function timetableEntryAttributes(array $fixtures, Period $period, int $weekday = 1, ?string $validFrom = null, ?string $teacherId = null): array
{
    return [
        'school_id' => timetableKey($fixtures['school']),
        'class_id' => $fixtures['subject']->class_id,
        'group_id' => $fixtures['subject']->group_id,
        'class_subject_id' => timetableKey($fixtures['subject']),
        'weekday' => $weekday,
        'period_id' => timetableKey($period),
        'room_id' => timetableKey($fixtures['room']),
        'teacher_id' => $teacherId,
        'substitution_for_teacher_id' => null,
        'substitution_reason' => null,
        'week_parity' => 'any',
        'valid_from' => $validFrom ?? now($fixtures['school']->timezone)->toDateString(),
        'valid_to' => null,
    ];
}

function timetableKey(Model|string $model): string
{
    if (is_string($model)) {
        return $model;
    }

    $key = $model->getKey();

    if (! is_string($key)) {
        throw new LogicException('Timetable fixture must persist UUID keys.');
    }

    return $key;
}

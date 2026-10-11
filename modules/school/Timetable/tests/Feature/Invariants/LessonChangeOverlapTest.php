<?php

declare(strict_types=1);

require_once __DIR__.'/TimetableInvariantFixtures.php';

use Carbon\CarbonImmutable;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Validation\ValidationException;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetScopeLevel;
use SchoolOrg\Domain\Models\School;
use Timetable\Application\Ports\Platform\SettingsPort;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\Period;

beforeEach(function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-14 12:00:00', 'Europe/Moscow'));
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    SetScopeLevel::query()->where('key', 'school')->update(['is_active' => true]);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('rejects an added lesson in an occupied room', function (): void {
    $school = School::factory()->create();

    app(abstract: TenantContext::class)->runFor(new TenantKey('school', invariantKey($school)), function () use ($school): void {
        $first = invariantFixtures(school: $school, teacherId: null);
        $second = invariantFixtures(school: $school, teacherId: null);
        $schedule = BellSchedule::factory()->create(['school_id' => invariantKey($school)]);
        $period = Period::factory()->create(['school_id' => invariantKey($school), 'bell_schedule_id' => invariantKey($schedule), 'starts_at' => '09:30:00', 'ends_at' => '10:15:00']);
        $writer = timetableWriter();
        app(abstract: SettingsPort::class)->put(key: 'sch.room_overlap_check_mode', level: 'school', scopeId: invariantKey($school), value: 'enforce');
        $writer->createEntry(attributes: invariantEntryAttributes(fixtures: $first, school: $school, period: $first['period'], teacherId: null));

        expect(fn () => $writer->createLessonChange(attributes: [
            'school_id' => invariantKey($school), 'date' => '2026-09-14', 'timetable_entry_id' => null,
            'change_type' => 'added', 'moved_to_date' => null, 'substitute_teacher_id' => null,
            'room_id' => invariantKey($first['room']), 'period_id' => invariantKey($period),
            'class_subject_id' => invariantKey($second['subject']), 'comment' => null,
            'created_by' => invariantKey(User::factory()->create()),
        ]))->toThrow(ValidationException::class);
    });
});

it('permits an added lesson without a timed period', function (): void {
    $school = School::factory()->create();

    app(abstract: TenantContext::class)->runFor(new TenantKey('school', invariantKey($school)), function () use ($school): void {
        $fixtures = invariantFixtures(school: $school, teacherId: null);
        $writer = timetableWriter();

        expect($writer->createLessonChange(attributes: [
            'school_id' => invariantKey($school), 'date' => '2026-09-14', 'timetable_entry_id' => null,
            'change_type' => 'added', 'moved_to_date' => null, 'substitute_teacher_id' => null,
            'room_id' => null, 'period_id' => null, 'class_subject_id' => invariantKey($fixtures['subject']),
            'comment' => null, 'created_by' => invariantKey(User::factory()->create()),
        ]))->toBeObject();
    });
});

it('rejects an added lesson that conflicts with an already substituted teacher', function (): void {
    $school = School::factory()->create();
    $originalTeacher = User::factory()->create();
    $substitute = User::factory()->create();

    app(abstract: TenantContext::class)->runFor(new TenantKey('school', invariantKey($school)), function () use ($school, $originalTeacher, $substitute): void {
        $first = invariantFixtures(school: $school, teacherId: invariantKey($originalTeacher));
        $second = invariantFixtures(school: $school, teacherId: invariantKey($substitute));
        $writer = timetableWriter();
        $entry = $writer->createEntry(attributes: invariantEntryAttributes(fixtures: $first, school: $school, period: $first['period'], teacherId: invariantKey($originalTeacher)));

        $writer->createLessonChange(attributes: [
            'school_id' => invariantKey($school), 'date' => '2026-09-14', 'timetable_entry_id' => invariantKey($entry),
            'change_type' => 'substituted', 'moved_to_date' => null, 'substitute_teacher_id' => invariantKey($substitute),
            'room_id' => null, 'period_id' => null, 'class_subject_id' => null, 'comment' => null,
            'created_by' => invariantKey($originalTeacher),
        ]);

        expect(fn () => $writer->createLessonChange(attributes: [
            'school_id' => invariantKey($school), 'date' => '2026-09-14', 'timetable_entry_id' => null,
            'change_type' => 'added', 'moved_to_date' => null, 'substitute_teacher_id' => invariantKey($substitute),
            'room_id' => invariantKey($second['room']), 'period_id' => invariantKey($first['period']),
            'class_subject_id' => invariantKey($second['subject']), 'comment' => null,
            'created_by' => invariantKey($originalTeacher),
        ]))->toThrow(ValidationException::class);
    });
});

it('lets a cancelled lesson free its room for an added lesson', function (): void {
    $school = School::factory()->create();

    app(abstract: TenantContext::class)->runFor(new TenantKey('school', invariantKey($school)), function () use ($school): void {
        $first = invariantFixtures(school: $school, teacherId: null);
        $second = invariantFixtures(school: $school, teacherId: null);
        $writer = timetableWriter();
        $entry = $writer->createEntry(attributes: invariantEntryAttributes(fixtures: $first, school: $school, period: $first['period'], teacherId: null));
        app(abstract: SettingsPort::class)->put(key: 'sch.room_overlap_check_mode', level: 'school', scopeId: invariantKey($school), value: 'enforce');

        $writer->createLessonChange(attributes: [
            'school_id' => invariantKey($school), 'date' => '2026-09-14', 'timetable_entry_id' => invariantKey($entry),
            'change_type' => 'cancelled', 'moved_to_date' => null, 'substitute_teacher_id' => null,
            'room_id' => null, 'period_id' => null, 'class_subject_id' => null, 'comment' => null,
            'created_by' => invariantKey(User::factory()->create()),
        ]);

        expect($writer->createLessonChange(attributes: [
            'school_id' => invariantKey($school), 'date' => '2026-09-14', 'timetable_entry_id' => null,
            'change_type' => 'added', 'moved_to_date' => null, 'substitute_teacher_id' => null,
            'room_id' => invariantKey($first['room']), 'period_id' => invariantKey($first['period']),
            'class_subject_id' => invariantKey($second['subject']), 'comment' => null,
            'created_by' => invariantKey(User::factory()->create()),
        ]))->toBeObject();
    });
});

it('rejects a second added lesson in the effective day grid', function (): void {
    $school = School::factory()->create();
    $teacher = User::factory()->create();

    app(abstract: TenantContext::class)->runFor(new TenantKey('school', invariantKey($school)), function () use ($school, $teacher): void {
        $first = invariantFixtures(school: $school, teacherId: invariantKey($teacher));
        $second = invariantFixtures(school: $school, teacherId: invariantKey($teacher));
        $writer = timetableWriter();

        $writer->createLessonChange(attributes: [
            'school_id' => invariantKey($school), 'date' => '2026-09-14', 'timetable_entry_id' => null,
            'change_type' => 'added', 'moved_to_date' => null, 'substitute_teacher_id' => invariantKey($teacher),
            'room_id' => invariantKey($first['room']), 'period_id' => invariantKey($first['period']),
            'class_subject_id' => invariantKey($first['subject']), 'comment' => null,
            'created_by' => invariantKey($teacher),
        ]);

        expect(fn () => $writer->createLessonChange(attributes: [
            'school_id' => invariantKey($school), 'date' => '2026-09-14', 'timetable_entry_id' => null,
            'change_type' => 'added', 'moved_to_date' => null, 'substitute_teacher_id' => invariantKey($teacher),
            'room_id' => invariantKey($second['room']), 'period_id' => invariantKey($first['period']),
            'class_subject_id' => invariantKey($second['subject']), 'comment' => null,
            'created_by' => invariantKey($teacher),
        ]))->toThrow(ValidationException::class);
    });
});

it('rejects a second moved lesson in the effective day grid', function (): void {
    $school = School::factory()->create();

    app(abstract: TenantContext::class)->runFor(new TenantKey('school', invariantKey($school)), function () use ($school): void {
        $first = invariantFixtures(school: $school, teacherId: null);
        $second = invariantFixtures(school: $school, teacherId: null);
        $writer = timetableWriter();
        $firstEntry = $writer->createEntry(attributes: invariantEntryAttributes(fixtures: $first, school: $school, period: $first['period'], teacherId: null));
        $secondEntry = $writer->createEntry(attributes: array_replace(
            invariantEntryAttributes(fixtures: $second, school: $school, period: $second['period'], teacherId: null),
            ['room_id' => invariantKey($first['room'])],
        ));
        app(abstract: SettingsPort::class)->put(key: 'sch.room_overlap_check_mode', level: 'school', scopeId: invariantKey($school), value: 'enforce');

        $writer->createLessonChange(attributes: [
            'school_id' => invariantKey($school), 'date' => '2026-09-14', 'timetable_entry_id' => invariantKey($firstEntry),
            'change_type' => 'moved', 'moved_to_date' => '2026-09-15', 'substitute_teacher_id' => null,
            'room_id' => null, 'period_id' => invariantKey($first['period']), 'class_subject_id' => null,
            'comment' => null, 'created_by' => invariantKey(User::factory()->create()),
        ]);

        expect(fn () => $writer->createLessonChange(attributes: [
            'school_id' => invariantKey($school), 'date' => '2026-09-14', 'timetable_entry_id' => invariantKey($secondEntry),
            'change_type' => 'moved', 'moved_to_date' => '2026-09-15', 'substitute_teacher_id' => null,
            'room_id' => null, 'period_id' => invariantKey($first['period']), 'class_subject_id' => null,
            'comment' => null, 'created_by' => invariantKey(User::factory()->create()),
        ]))->toThrow(ValidationException::class);
    });
});

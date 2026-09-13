<?php

declare(strict_types=1);

require_once __DIR__.'/TimetableInvariantFixtures.php';

use Database\Seeders\SetDefinitionsSeeder;
use Identity\Domain\Models\User;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetScopeLevel;
use SchoolOrg\Domain\Models\School;
use Timetable\Contracts\TimetableWriter;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\Period;

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    SetScopeLevel::query()->where('key', 'school')->update(['is_active' => true]);
});

it('rejects an added lesson in an occupied room', function (): void {
    $school = School::factory()->create();

    app(abstract: TenantContext::class)->runForSchool(schoolId: invariantKey($school), operation: function () use ($school): void {
        $first = invariantFixtures(school: $school, teacherId: null);
        $second = invariantFixtures(school: $school, teacherId: null);
        $schedule = BellSchedule::factory()->create(['school_id' => invariantKey($school)]);
        $period = Period::factory()->create(['school_id' => invariantKey($school), 'bell_schedule_id' => invariantKey($schedule), 'starts_at' => '09:30:00', 'ends_at' => '10:15:00']);
        $writer = app(abstract: TimetableWriter::class);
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

    app(abstract: TenantContext::class)->runForSchool(schoolId: invariantKey($school), operation: function () use ($school): void {
        $fixtures = invariantFixtures(school: $school, teacherId: null);
        $writer = app(abstract: TimetableWriter::class);

        expect($writer->createLessonChange(attributes: [
            'school_id' => invariantKey($school), 'date' => '2026-09-14', 'timetable_entry_id' => null,
            'change_type' => 'added', 'moved_to_date' => null, 'substitute_teacher_id' => null,
            'room_id' => null, 'period_id' => null, 'class_subject_id' => invariantKey($fixtures['subject']),
            'comment' => null, 'created_by' => invariantKey(User::factory()->create()),
        ]))->toBeObject();
    });
});

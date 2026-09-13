<?php

declare(strict_types=1);

require_once __DIR__.'/TimetableInvariantFixtures.php';

use Database\Seeders\SetDefinitionsSeeder;
use Illuminate\Support\Facades\Log;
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

it('allows or rejects room overlap according to the school mode', function (): void {
    $school = School::factory()->create();

    app(abstract: TenantContext::class)->runForSchool(schoolId: invariantKey($school), operation: function () use ($school): void {
        $first = invariantFixtures(school: $school, teacherId: null);
        $second = invariantFixtures(school: $school, teacherId: null);
        $third = invariantFixtures(school: $school, teacherId: null);
        $schedule = BellSchedule::factory()->create(['school_id' => invariantKey($school)]);
        $period = Period::factory()->create(['school_id' => invariantKey($school), 'bell_schedule_id' => invariantKey($schedule), 'starts_at' => '09:30:00', 'ends_at' => '10:15:00']);
        $writer = app(abstract: TimetableWriter::class);
        $writer->createEntry(attributes: invariantEntryAttributes(fixtures: $first, school: $school, period: $first['period'], teacherId: null));
        $candidate = invariantEntryAttributes(fixtures: $second, school: $school, period: $period, teacherId: null);
        $candidate['room_id'] = invariantKey($first['room']);

        app(abstract: SettingsPort::class)->put(key: 'sch.room_overlap_check_mode', level: 'school', scopeId: invariantKey($school), value: 'enforce');
        expect(fn () => $writer->createEntry(attributes: $candidate))->toThrow(ValidationException::class);

        Log::spy();
        app(abstract: SettingsPort::class)->put(key: 'sch.room_overlap_check_mode', level: 'school', scopeId: invariantKey($school), value: 'warn');
        expect($writer->createEntry(attributes: $candidate))->toBeObject();
        Log::shouldHaveReceived('warning')->once();

        $offCandidate = invariantEntryAttributes(fixtures: $third, school: $school, period: $period, teacherId: null);
        $offCandidate['room_id'] = invariantKey($first['room']);
        app(abstract: SettingsPort::class)->put(key: 'sch.room_overlap_check_mode', level: 'school', scopeId: invariantKey($school), value: 'off');
        expect($writer->createEntry(attributes: $offCandidate))->toBeObject();
    });
});

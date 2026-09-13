<?php

declare(strict_types=1);

require_once __DIR__.'/TimetableInvariantFixtures.php';

use Identity\Domain\Models\User;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\School;
use Timetable\Contracts\TimetableWriter;
use Timetable\Domain\Invariants\SlotOverlapPredicate;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\Period;

it('Inv13 rejects an overlapping teacher slot from a different bell schedule', function (): void {
    $school = School::factory()->create();
    $teacher = User::factory()->create();

    app(abstract: TenantContext::class)->runForSchool(schoolId: invariantKey($school), operation: function () use ($school, $teacher): void {
        $first = invariantFixtures(school: $school, teacherId: invariantKey($teacher));
        $second = invariantFixtures(school: $school, teacherId: invariantKey($teacher));
        $overlappingSchedule = BellSchedule::factory()->create(['school_id' => invariantKey($school)]);
        $overlappingPeriod = Period::factory()->create([
            'school_id' => invariantKey($school),
            'bell_schedule_id' => invariantKey($overlappingSchedule),
            'starts_at' => '09:30:00',
            'ends_at' => '10:15:00',
        ]);
        $writer = app(abstract: TimetableWriter::class);

        $writer->createEntry(attributes: invariantEntryAttributes(
            fixtures: $first,
            school: $school,
            period: $first['period'],
            teacherId: invariantKey($teacher),
        ));

        $candidate = invariantEntryAttributes(
            fixtures: $second,
            school: $school,
            period: $overlappingPeriod,
            teacherId: invariantKey($teacher),
        );

        expect(app(abstract: SlotOverlapPredicate::class)->detect(attributes: $candidate)->sole()->teacher)->toBeTrue()
            ->and(fn () => $writer->createEntry(attributes: $candidate))->toThrow(ValidationException::class);
    });
});

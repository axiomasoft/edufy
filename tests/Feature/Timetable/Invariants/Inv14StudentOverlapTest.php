<?php

declare(strict_types=1);

require_once __DIR__.'/TimetableInvariantFixtures.php';

use Contingent\Domain\Models\StudentEnrollment;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\School;
use Timetable\Contracts\TimetableWriter;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\Period;

it('Inv14 rejects a student shared by a class and a subgroup', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();

    app(abstract: TenantContext::class)->runForSchool(schoolId: invariantKey($school), operation: function () use ($school, $student): void {
        $first = invariantFixtures(school: $school, teacherId: null);
        $second = invariantFixtures(school: $school, teacherId: null);
        $group = ClassGroup::query()->where('class_id', invariantKey($second['class']))->sole();
        Model::withoutEvents(function () use ($school, $student, $first, $second, $group): void {
            StudentEnrollment::factory()->create(['school_id' => invariantKey($school), 'student_id' => invariantKey($student), 'class_id' => invariantKey($first['class'])]);
            ClassGroupMember::factory()->create(['school_id' => invariantKey($school), 'group_id' => invariantKey($group), 'student_id' => invariantKey($student)]);
            $second['subject']->update(['class_id' => null, 'group_id' => invariantKey($group)]);
        });
        $schedule = BellSchedule::factory()->create(['school_id' => invariantKey($school)]);
        $period = Period::factory()->create(['school_id' => invariantKey($school), 'bell_schedule_id' => invariantKey($schedule), 'starts_at' => '09:30:00', 'ends_at' => '10:15:00']);
        $writer = app(abstract: TimetableWriter::class);
        $writer->createEntry(attributes: invariantEntryAttributes(fixtures: $first, school: $school, period: $first['period'], teacherId: null));
        $candidate = invariantEntryAttributes(fixtures: $second, school: $school, period: $period, teacherId: null);
        $candidate['class_id'] = null;
        $candidate['group_id'] = invariantKey($group);

        expect(fn () => $writer->createEntry(attributes: $candidate))->toThrow(ValidationException::class);
    });
});

it('Inv14 permits distinct subgroups with no shared active students', function (): void {
    $school = School::factory()->create();

    app(abstract: TenantContext::class)->runForSchool(schoolId: invariantKey($school), operation: function () use ($school): void {
        $first = invariantFixtures(school: $school, teacherId: null);
        $second = invariantFixtures(school: $school, teacherId: null);
        $firstGroup = ClassGroup::query()->where('class_id', invariantKey($first['class']))->sole();
        $secondGroup = ClassGroup::query()->where('class_id', invariantKey($second['class']))->sole();
        $first['subject']->update(['class_id' => null, 'group_id' => invariantKey($firstGroup)]);
        $second['subject']->update(['class_id' => null, 'group_id' => invariantKey($secondGroup)]);
        $schedule = BellSchedule::factory()->create(['school_id' => invariantKey($school)]);
        $period = Period::factory()->create(['school_id' => invariantKey($school), 'bell_schedule_id' => invariantKey($schedule), 'starts_at' => '09:30:00', 'ends_at' => '10:15:00']);
        $writer = app(abstract: TimetableWriter::class);
        $firstAttributes = invariantEntryAttributes(fixtures: $first, school: $school, period: $first['period'], teacherId: null);
        $firstAttributes['class_id'] = null;
        $firstAttributes['group_id'] = invariantKey($firstGroup);
        $writer->createEntry(attributes: $firstAttributes);
        $candidate = invariantEntryAttributes(fixtures: $second, school: $school, period: $period, teacherId: null);
        $candidate['class_id'] = null;
        $candidate['group_id'] = invariantKey($secondGroup);

        expect($writer->createEntry(attributes: $candidate))->toBeObject();
    });
});

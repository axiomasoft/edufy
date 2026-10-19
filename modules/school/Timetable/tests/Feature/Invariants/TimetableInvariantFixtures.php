<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Model;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\Period;

require_once dirname(__DIR__).'/TimetableWriterTestAdapter.php';

/** @return array{class: SchoolClass, period: Period, room: Room, subject: ClassSubject} */
function invariantFixtures(School $school, ?string $teacherId): array
{
    return app(abstract: TenantContext::class)->runFor(new TenantKey('school', invariantKey($school)), function () use ($school, $teacherId): array {
        $year = AcademicYear::query()->firstOrCreate(
            attributes: ['school_id' => invariantKey($school), 'name' => '2026/2027'],
            values: ['starts_on' => '2026-09-01', 'ends_on' => '2027-05-31', 'is_current' => false],
        );
        $class = SchoolClass::factory()->create(['school_id' => invariantKey($school), 'academic_year_id' => invariantKey($year)]);
        ClassGroup::factory()->create(['school_id' => invariantKey($school), 'academic_year_id' => invariantKey($year), 'class_id' => invariantKey($class)]);
        $subject = ClassSubject::factory()->create([
            'school_id' => invariantKey($school),
            'class_id' => invariantKey($class),
            'group_id' => null,
            'discipline_id' => invariantKey(Discipline::factory()->create()),
            'teacher_id' => $teacherId,
        ]);
        $schedule = BellSchedule::factory()->create(['school_id' => invariantKey($school)]);
        $period = Period::factory()->create(['school_id' => invariantKey($school), 'bell_schedule_id' => invariantKey($schedule)]);

        return compact('class', 'period', 'subject') + ['room' => Room::factory()->create(['school_id' => invariantKey($school)])];
    });
}

/** @param array{class: SchoolClass, period: Period, room: Room, subject: ClassSubject} $fixtures
 * @return array<string, mixed>
 */
function invariantEntryAttributes(array $fixtures, School $school, Period $period, ?string $teacherId): array
{
    return [
        'school_id' => invariantKey($school),
        'class_id' => invariantKey($fixtures['class']),
        'group_id' => null,
        'class_subject_id' => invariantKey($fixtures['subject']),
        'weekday' => 1,
        'period_id' => invariantKey($period),
        'room_id' => invariantKey($fixtures['room']),
        'teacher_id' => $teacherId,
        'substitution_for_teacher_id' => null,
        'substitution_reason' => null,
        'week_parity' => 'any',
        'valid_from' => now($school->timezone)->toDateString(),
        'valid_to' => null,
    ];
}

function invariantKey(Model $model): string
{
    return (string) $model->getKey();
}

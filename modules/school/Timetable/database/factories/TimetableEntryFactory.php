<?php

declare(strict_types=1);

namespace Timetable\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\ClassSubject;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

/** @extends Factory<TimetableEntry> */
final class TimetableEntryFactory extends Factory
{
    protected $model = TimetableEntry::class;

    public function definition(): array
    {
        return ['school_id' => fake()->uuid(), 'class_id' => null, 'group_id' => fake()->uuid(), 'class_subject_id' => ClassSubject::factory(), 'weekday' => 1, 'period_id' => Period::factory(), 'room_id' => null, 'teacher_id' => null, 'substitution_for_teacher_id' => null, 'substitution_reason' => null, 'week_parity' => 'any', 'valid_from' => today()->toDateString(), 'valid_to' => null];
    }
}

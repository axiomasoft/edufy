<?php

declare(strict_types=1);

namespace Timetable\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Timetable\Domain\Models\LessonChange;

/** @extends Factory<LessonChange> */
final class LessonChangeFactory extends Factory
{
    protected $model = LessonChange::class;

    public function definition(): array
    {
        return ['school_id' => fake()->uuid(), 'date' => today()->toDateString(), 'timetable_entry_id' => null, 'change_type' => 'cancelled', 'moved_to_date' => null, 'substitute_teacher_id' => null, 'room_id' => null, 'period_id' => null, 'class_subject_id' => null, 'comment' => null, 'created_by' => (string) Str::uuid7()];
    }
}

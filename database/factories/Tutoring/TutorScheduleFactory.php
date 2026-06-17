<?php

declare(strict_types=1);

namespace Database\Factories\Tutoring;

use App\Enums\Tutoring\ScheduleStatus;
use App\Enums\Tutoring\ScheduleType;
use App\Models\Education\Discipline;
use App\Models\Tutoring\TutorSchedule;
use App\Models\Tutoring\TutorStudent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TutorSchedule>
 */
class TutorScheduleFactory extends Factory
{
    protected $model = TutorSchedule::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tutor_student_id' => TutorStudent::factory(),
            'course_id' => null,
            'discipline_id' => Discipline::factory(),
            'schedule_type' => ScheduleType::Recurring,
            'weekday' => fake()->numberBetween(1, 7),
            'start_time' => '16:00:00',
            'planned_duration_min' => 45,
            'timezone' => 'Europe/Moscow',
            'starts_on' => now()->toDateString(),
            'ends_on' => null,
            'next_lesson_at' => null,
            'status' => ScheduleStatus::Active,
        ];
    }
}

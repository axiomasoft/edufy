<?php

declare(strict_types=1);

namespace Database\Factories\Lesson;

use App\Enums\Lesson\LessonStatus;
use App\Enums\Lesson\LessonType;
use App\Models\Education\Discipline;
use App\Models\Lesson\Lesson;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Lesson>
 */
class LessonFactory extends Factory
{
    protected $model = Lesson::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_id' => User::factory(),
            'lesson_type' => LessonType::Tutoring,
            'status' => LessonStatus::Scheduled,
            'discipline_id' => Discipline::factory(),
            'school_id' => null,
            'class_id' => null,
            'tutor_student_id' => null,
            'course_id' => null,
            'course_step_id' => null,
            'material_id' => null,
            'textbook_page_from' => null,
            'textbook_page_to' => null,
            'methodology_id' => null,
            'ai_session_id' => null,
            'scheduled_at' => now()->addDay(),
            'started_at' => null,
            'ended_at' => null,
            'duration_sec' => null,
            'planned_duration_min' => 45,
            'missed_reason' => null,
            'missed_comment' => null,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Database\Factories\Course;

use App\Enums\Course\CourseProgressStatus;
use App\Models\Course\Course;
use App\Models\Course\StudentCourseProgress;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StudentCourseProgress>
 */
class StudentCourseProgressFactory extends Factory
{
    protected $model = StudentCourseProgress::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_id' => User::factory(),
            'course_id' => Course::factory(),
            'tutor_student_id' => null,
            'current_step_id' => null,
            'completed_steps' => 0,
            'total_steps' => 10,
            'started_at' => now(),
            'completed_at' => null,
            'status' => CourseProgressStatus::InProgress,
        ];
    }
}

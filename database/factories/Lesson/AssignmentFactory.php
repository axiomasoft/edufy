<?php

declare(strict_types=1);

namespace Database\Factories\Lesson;

use App\Enums\Lesson\AssignmentSource;
use App\Models\Education\Discipline;
use App\Models\Lesson\Assignment;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Assignment>
 */
class AssignmentFactory extends Factory
{
    protected $model = Assignment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'source' => AssignmentSource::Teacher,
            'created_by' => null,
            'class_id' => null,
            'student_id' => User::factory(),
            'discipline_id' => Discipline::factory(),
            'material_id' => null,
            'textbook_page_id' => null,
            'course_step_id' => null,
            'title' => fake()->sentence(4),
            'description' => fake()->paragraph(),
            'topics' => ['quadratic_equations'],
            'due_at' => now()->addDays(3),
        ];
    }
}

<?php

declare(strict_types=1);

namespace Database\Factories\Course;

use App\Enums\Course\CourseStepType;
use App\Models\Course\Course;
use App\Models\Course\CourseStep;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CourseStep>
 */
class CourseStepFactory extends Factory
{
    protected $model = CourseStep::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'course_id' => Course::factory(),
            'step_number' => fake()->unique()->numberBetween(1, 100),
            'title' => fake()->sentence(4),
            'type' => fake()->randomElement(CourseStepType::cases()),
            'content' => fake()->paragraph(),
            'topics' => ['discriminant'],
            'material_id' => null,
            'textbook_page_id' => null,
            'estimated_minutes' => fake()->numberBetween(5, 30),
        ];
    }
}

<?php

declare(strict_types=1);

namespace Database\Factories\Course;

use App\Enums\Course\CourseScope;
use App\Models\Course\Course;
use App\Models\Education\Discipline;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Course>
 */
class CourseFactory extends Factory
{
    protected $model = Course::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'discipline_id' => Discipline::factory(),
            'title' => fake()->sentence(3),
            'description' => fake()->paragraph(),
            'target_weak_topics' => ['discriminant', 'factoring'],
            'grade_from' => 8,
            'grade_to' => 9,
            'estimated_lessons' => fake()->numberBetween(5, 20),
            'methodology_id' => null,
            'scope' => CourseScope::Both,
            'is_published' => true,
            'created_by' => null,
        ];
    }
}

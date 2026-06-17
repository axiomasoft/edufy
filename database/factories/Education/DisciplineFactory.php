<?php

declare(strict_types=1);

namespace Database\Factories\Education;

use App\Models\Education\Discipline;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Discipline>
 */
class DisciplineFactory extends Factory
{
    protected $model = Discipline::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->slug(2),
            'name' => fake()->words(2, true),
            'parent_id' => null,
            'grade_from' => 1,
            'grade_to' => 11,
            'is_active' => true,
        ];
    }
}

<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\Discipline;

/** @extends Factory<Discipline> */
final class DisciplineFactory extends Factory
{
    protected $model = Discipline::class;

    public function definition(): array
    {
        return ['code' => fake()->unique()->bothify('DISC-####'), 'name' => fake()->words(asText: true), 'parent_id' => null, 'grade_from' => null, 'grade_to' => null, 'is_active' => true];
    }
}

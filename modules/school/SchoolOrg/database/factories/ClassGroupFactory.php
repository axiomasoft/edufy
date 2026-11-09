<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\ClassGroup;

/** @extends Factory<ClassGroup> */
final class ClassGroupFactory extends Factory
{
    protected $model = ClassGroup::class;

    public function definition(): array
    {
        return ['school_id' => fake()->uuid(), 'academic_year_id' => fake()->uuid(), 'class_id' => null, 'name' => 'group-'.fake()->unique()->bothify('????####'), 'kind' => 'profile', 'is_active' => true];
    }
}

<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\SchoolType;

/** @extends Factory<SchoolType> */
final class SchoolTypeFactory extends Factory
{
    protected $model = SchoolType::class;

    public function definition(): array
    {
        return ['code' => fake()->unique()->slug(2), 'name' => fake()->company(), 'description' => null, 'is_active' => true];
    }
}

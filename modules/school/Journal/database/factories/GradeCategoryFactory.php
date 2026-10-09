<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Journal\Domain\Models\GradeCategory;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<GradeCategory> */
final class GradeCategoryFactory extends Factory
{
    protected $model = GradeCategory::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'name' => 'Classwork', 'weight' => 1, 'color' => null, 'is_active' => true];
    }
}

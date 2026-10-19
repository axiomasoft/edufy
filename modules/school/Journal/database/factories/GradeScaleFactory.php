<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Journal\Domain\Models\GradeScale;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<GradeScale> */
final class GradeScaleFactory extends Factory
{
    protected $model = GradeScale::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'name' => 'Five-point', 'scale_type' => 'numeric_5', 'config' => ['values' => ['1', '2', '3', '4', '5']], 'is_active' => true];
    }
}

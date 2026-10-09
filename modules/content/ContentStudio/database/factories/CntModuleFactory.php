<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CntModule> */
final class CntModuleFactory extends Factory
{
    protected $model = CntModule::class;

    public function definition(): array
    {
        return [
            'course_id' => CntCourse::factory(),
            'sequence' => 1,
            'title' => fake()->sentence(3),
            'summary' => fake()->optional()->paragraph(),
            'target_duration_minutes' => fake()->numberBetween(10, 18),
            'status' => ContentModuleStatus::Decomposed->value,
        ];
    }
}

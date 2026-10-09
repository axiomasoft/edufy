<?php

declare(strict_types=1);

namespace Contingent\Database\Factories;

use Contingent\Domain\Models\PromotionFact;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PromotionFact> */
final class PromotionFactFactory extends Factory
{
    protected $model = PromotionFact::class;

    public function definition(): array
    {
        return [
            'school_id' => fake()->uuid(),
            'student_id' => fake()->uuid(),
            'from_enrollment_id' => fake()->uuid(),
            'to_enrollment_id' => fake()->uuid(),
            'academic_year_id' => fake()->uuid(),
            'source_grade' => 9,
            'stage' => 'annual',
            'edge' => 'promotion.promote',
        ];
    }
}

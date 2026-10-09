<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Journal\Domain\Models\GiaAdmission;
use Journal\Domain\Models\GiaResult;

/** @extends Factory<GiaResult> */
final class GiaResultFactory extends Factory
{
    protected $model = GiaResult::class;

    public function definition(): array
    {
        return ['school_id' => fake()->uuid(), 'student_id' => fake()->uuid(), 'admission_id' => GiaAdmission::factory(), 'discipline_id' => fake()->uuid(), 'exam_form' => 'oge', 'held_on' => '2026-06-01'];
    }
}

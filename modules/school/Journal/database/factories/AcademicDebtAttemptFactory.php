<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Journal\Domain\Models\AcademicDebt;
use Journal\Domain\Models\AcademicDebtAttempt;

/** @extends Factory<AcademicDebtAttempt> */
final class AcademicDebtAttemptFactory extends Factory
{
    protected $model = AcademicDebtAttempt::class;

    public function definition(): array
    {
        return ['debt_id' => AcademicDebt::factory(), 'attempt_no' => 1, 'scheduled_on' => '2026-06-15', 'by_commission' => false];
    }
}

<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<AcademicYear> */
final class AcademicYearFactory extends Factory
{
    protected $model = AcademicYear::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'name' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-05-31', 'is_current' => false];
    }
}

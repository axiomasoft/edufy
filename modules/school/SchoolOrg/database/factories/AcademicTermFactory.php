<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<AcademicTerm> */
final class AcademicTermFactory extends Factory
{
    protected $model = AcademicTerm::class;

    public function definition(): array
    {
        return ['academic_year_id' => AcademicYear::factory(), 'school_id' => School::factory(), 'term_type' => 'quarter', 'number' => 1, 'name' => 'First quarter', 'grade_from' => null, 'grade_to' => null, 'starts_on' => '2026-09-01', 'ends_on' => '2026-10-31'];
    }
}

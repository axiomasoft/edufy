<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Journal\Domain\Models\AcademicDebt;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<AcademicDebt> */
final class AcademicDebtFactory extends Factory
{
    protected $model = AcademicDebt::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'student_id' => User::factory(), 'class_subject_id' => ClassSubject::factory(), 'academic_year_id' => AcademicYear::factory(), 'opened_on' => '2026-05-30', 'deadline_on' => '2027-05-30', 'status' => 'open', 'created_by' => fake()->uuid()];
    }
}

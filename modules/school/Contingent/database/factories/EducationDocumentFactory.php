<?php

declare(strict_types=1);

namespace Contingent\Database\Factories;

use Contingent\Domain\Models\EducationDocument;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<EducationDocument> */
final class EducationDocumentFactory extends Factory
{
    protected $model = EducationDocument::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'student_id' => (string) Str::uuid7(), 'academic_year_id' => AcademicYear::factory(), 'level' => 'basic_general', 'blank_number' => fake()->unique()->bothify('??######'), 'registry_no' => fake()->unique()->numberBetween(1, 9999), 'issued_on' => '2026-06-20', 'issued_by' => fake()->uuid()];
    }
}

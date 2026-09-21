<?php

declare(strict_types=1);

namespace Government\Database\Factories;

use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\Ministry;
use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<GovSchoolContingentSnapshot> */
final class GovSchoolContingentSnapshotFactory extends Factory
{
    protected $model = GovSchoolContingentSnapshot::class;

    public function definition(): array
    {
        $school = School::factory()->create();

        return [
            'school_id' => $school->id,
            'ministry_id' => Ministry::factory(),
            'academic_year_id' => AcademicYear::factory()->create(['school_id' => $school->id])->id,
            'form_regulation_ref' => '483/2025-09-16',
            'form_okud' => '0609562',
            'reporting_year_label' => '2025/2026',
            'snapshot_date' => now('UTC')->toDateString(),
            'students_total' => fake()->numberBetween(100, 500),
            'students_by_grade' => ['1' => 20, '2' => 22],
            'admissions_count' => 0,
            'withdrawals_count' => 0,
            'graduates_count' => 0,
            'staff_total' => 30,
            'payload' => [],
            'payload_schema_version' => 'oo1-483-v1',
            'submitted_at' => null,
            'is_backfill' => false,
        ];
    }
}

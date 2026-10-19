<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Journal\Domain\Models\GiaAdmission;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<GiaAdmission> */
final class GiaAdmissionFactory extends Factory
{
    protected $model = GiaAdmission::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'student_id' => (string) Str::uuid7(), 'academic_year_id' => AcademicYear::factory(), 'level' => 'basic_general', 'status' => 'pending'];
    }

    public function admitted(): self
    {
        return $this->state(fn (): array => ['status' => 'admitted', 'no_academic_debt' => true, 'curriculum_completed' => true, 'annual_marks_ok' => true, 'entrance_test_kind' => 'final_interview', 'entrance_test_result' => 'pass', 'decided_on' => '2026-05-25']);
    }
}

<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

/** @extends Factory<SchoolClass> */
final class SchoolClassFactory extends Factory
{
    protected $model = SchoolClass::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'name' => '7A', 'grade' => 7, 'academic_year_id' => AcademicYear::factory(), 'room_id' => null, 'is_active' => true];
    }
}

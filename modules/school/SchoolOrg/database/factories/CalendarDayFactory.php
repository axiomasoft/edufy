<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<CalendarDay> */
final class CalendarDayFactory extends Factory
{
    protected $model = CalendarDay::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'academic_year_id' => AcademicYear::factory(), 'date' => '2026-11-04', 'day_type' => 'holiday', 'grade' => null, 'class_id' => null, 'moved_from_weekday' => null, 'comment' => null];
    }
}

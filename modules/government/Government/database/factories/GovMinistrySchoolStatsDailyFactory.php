<?php

declare(strict_types=1);

namespace Government\Database\Factories;

use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\Ministry;
use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<GovMinistrySchoolStatsDaily> */
final class GovMinistrySchoolStatsDailyFactory extends Factory
{
    protected $model = GovMinistrySchoolStatsDaily::class;

    public function definition(): array
    {
        return [
            'ministry_id' => Ministry::factory(),
            'school_id' => School::factory(),
            'date' => now('UTC')->toDateString(),
            'avg_mark' => null,
            'students_active_count' => 0,
            'classes_count' => 0,
            'staff_active_count' => 0,
        ];
    }
}

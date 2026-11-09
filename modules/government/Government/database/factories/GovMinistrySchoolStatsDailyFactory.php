<?php

declare(strict_types=1);

namespace Government\Database\Factories;

use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\Ministry;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<GovMinistrySchoolStatsDaily> */
final class GovMinistrySchoolStatsDailyFactory extends Factory
{
    protected $model = GovMinistrySchoolStatsDaily::class;

    public function definition(): array
    {
        return [
            'ministry_id' => Ministry::factory(),
            'school_id' => (string) Str::uuid7(),
            'date' => now('UTC')->toDateString(),
            'avg_mark' => null,
            'students_active_count' => 0,
            'classes_count' => 0,
            'staff_active_count' => 0,
        ];
    }
}

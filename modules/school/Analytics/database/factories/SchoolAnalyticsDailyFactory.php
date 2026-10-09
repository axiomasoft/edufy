<?php

declare(strict_types=1);

namespace Analytics\Database\Factories;

use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<SchoolAnalyticsDaily> */
final class SchoolAnalyticsDailyFactory extends Factory
{
    protected $model = SchoolAnalyticsDaily::class;

    public function definition(): array
    {
        return [
            'school_id' => (string) Str::uuid7(),
            'date' => '2026-09-18',
        ];
    }
}

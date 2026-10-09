<?php

declare(strict_types=1);

namespace Moderation\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Moderation\Domain\Models\Report;

/** @extends Factory<Report> */
final class ReportFactory extends Factory
{
    protected $model = Report::class;

    public function definition(): array
    {
        return [
            'reportable_type' => 'users',
            'reportable_id' => (string) Str::uuid7(),
            'reason' => 'spam',
            'status' => 'open',
        ];
    }
}

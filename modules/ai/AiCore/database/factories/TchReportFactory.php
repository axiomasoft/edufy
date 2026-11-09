<?php

declare(strict_types=1);

namespace AiCore\Database\Factories;

use AiCore\Domain\Enums\TchReportStatus;
use AiCore\Domain\Models\TchReport;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<TchReport> */
final class TchReportFactory extends Factory
{
    protected $model = TchReport::class;

    public function definition(): array
    {
        return [
            'school_id' => (string) Str::uuid7(),
            'author_id' => (string) Str::uuid7(),
            'kind' => 'lesson_report',
            'source' => 'manual',
            'content_text' => fake()->paragraph(),
            'status' => TchReportStatus::Draft->value,
        ];
    }
}

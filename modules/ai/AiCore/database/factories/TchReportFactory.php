<?php

declare(strict_types=1);

namespace AiCore\Database\Factories;

use AiCore\Domain\Enums\TchReportStatus;
use AiCore\Domain\Models\TchReport;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<TchReport> */
final class TchReportFactory extends Factory
{
    protected $model = TchReport::class;

    public function definition(): array
    {
        return [
            'school_id' => School::factory(),
            'author_id' => User::factory(),
            'kind' => 'lesson_report',
            'source' => 'manual',
            'content_text' => fake()->paragraph(),
            'status' => TchReportStatus::Draft->value,
        ];
    }
}

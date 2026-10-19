<?php

declare(strict_types=1);

namespace AiCore\Database\Factories;

use AiCore\Domain\Enums\SummaryVisibility;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiTask;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<AiLessonSummary> */
final class AiLessonSummaryFactory extends Factory
{
    protected $model = AiLessonSummary::class;

    public function definition(): array
    {
        return [
            'school_id' => null,
            'student_id' => (string) Str::uuid7(),
            'lesson_id' => null,
            'audience' => 'parent',
            'summary' => fake()->paragraph(),
            'ai_task_id' => AiTask::factory(),
            'visibility_status' => SummaryVisibility::Published->value,
        ];
    }
}

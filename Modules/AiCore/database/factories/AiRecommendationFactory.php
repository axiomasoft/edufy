<?php

declare(strict_types=1);

namespace AiCore\Database\Factories;

use AiCore\Domain\Enums\RecommendationStatus;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTask;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AiRecommendation> */
final class AiRecommendationFactory extends Factory
{
    protected $model = AiRecommendation::class;

    public function definition(): array
    {
        return [
            'student_id' => User::factory(),
            'school_id' => null,
            'kind' => 'study_method',
            'title' => fake()->sentence(),
            'body' => fake()->paragraph(),
            'evidence' => ['marks' => []],
            'ai_task_id' => AiTask::factory(),
            'status' => RecommendationStatus::Draft->value,
            'is_premium' => true,
        ];
    }
}

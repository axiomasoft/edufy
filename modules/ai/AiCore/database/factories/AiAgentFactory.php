<?php

declare(strict_types=1);

namespace AiCore\Database\Factories;

use AiCore\Contracts\Enums\AgentAutonomy;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Models\AiAgent;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AiAgent> */
final class AiAgentFactory extends Factory
{
    protected $model = AiAgent::class;

    public function definition(): array
    {
        return [
            'code' => AgentCode::HomeworkCheck->value,
            'name' => fake()->words(3, true),
            'description' => fake()->sentence(),
            'autonomy' => AgentAutonomy::Confirm->value,
            'default_enabled' => true,
            'credit_price' => 1,
            'config' => [],
            'is_active' => true,
        ];
    }
}

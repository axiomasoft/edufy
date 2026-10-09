<?php

declare(strict_types=1);

namespace AiCore\Database\Factories;

use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AiTask> */
final class AiTaskFactory extends Factory
{
    protected $model = AiTask::class;

    public function definition(): array
    {
        return [
            'agent_id' => AiAgent::factory(),
            'agent_code' => AgentCode::HomeworkCheck->value,
            'school_id' => null,
            'credit_account_id' => null,
            'status' => AiTaskStatus::Queued->value,
            'confirm_required' => false,
            'estimate' => 0,
            'credits_cost' => 0,
        ];
    }
}

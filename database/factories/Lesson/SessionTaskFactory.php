<?php

declare(strict_types=1);

namespace Database\Factories\Lesson;

use App\Enums\Lesson\TaskSource;
use App\Enums\Lesson\TaskStatus;
use App\Models\AI\Session;
use App\Models\Lesson\SessionTask;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SessionTask>
 */
class SessionTaskFactory extends Factory
{
    protected $model = SessionTask::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ai_session_id' => Session::factory(),
            'assignment_id' => null,
            'task_text' => fake()->sentence(),
            'task_source' => TaskSource::AiGenerated,
            'status' => TaskStatus::InProgress,
            'attempts' => 0,
            'hints_used' => 0,
            'started_at' => now(),
            'completed_at' => null,
        ];
    }
}

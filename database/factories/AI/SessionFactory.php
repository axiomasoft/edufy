<?php

declare(strict_types=1);

namespace Database\Factories\AI;

use App\Enums\AI\SessionStatus;
use App\Models\AI\Session;
use App\Models\Education\Discipline;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Session>
 */
class SessionFactory extends Factory
{
    protected $model = Session::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lesson_id' => null,
            'student_id' => User::factory(),
            'school_id' => null,
            'class_id' => null,
            'discipline_id' => Discipline::factory(),
            'methodology_id' => null,
            'current_textbook_page' => null,
            'textbook_id' => null,
            'started_at' => now(),
            'ended_at' => null,
            'duration_sec' => null,
            'attention_avg' => null,
            'tasks_total' => 0,
            'tasks_completed' => 0,
            'hint_requests' => 0,
            'self_corrections' => 0,
            'llm_model' => 'claude-opus-4-8',
            'vlm_model' => null,
            'stt_provider' => null,
            'status' => SessionStatus::Active,
        ];
    }
}

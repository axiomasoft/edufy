<?php

declare(strict_types=1);

namespace Database\Factories\AI;

use App\Enums\AI\HintType;
use App\Enums\AI\VlmTriggerType;
use App\Models\AI\Session;
use App\Models\AI\VlmResult;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VlmResult>
 */
class VlmResultFactory extends Factory
{
    protected $model = VlmResult::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ai_session_id' => Session::factory(),
            'triggered_at' => now(),
            'trigger_type' => VlmTriggerType::Pause,
            'image_hash' => hash('sha256', fake()->text()),
            'recognized_text' => fake()->sentence(),
            'current_step' => fake()->sentence(),
            'progress_percent' => fake()->numberBetween(0, 100),
            'errors' => [['step' => 2, 'type' => 'sign_error', 'severity' => 'minor']],
            'hint_type' => HintType::Gentle,
            'pedagogy_tag' => 'socratic',
            'vlm_confidence' => fake()->randomFloat(2, 0.5, 1),
            'vlm_latency_ms' => fake()->numberBetween(200, 2000),
            'raw_response' => ['ok' => true],
        ];
    }
}

<?php

declare(strict_types=1);

namespace Database\Factories\AI;

use App\Enums\AI\CrisisAction;
use App\Enums\AI\CrisisCategory;
use App\Enums\AI\CrisisTriggerSource;
use App\Models\AI\CrisisEvent;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CrisisEvent>
 */
class CrisisEventFactory extends Factory
{
    protected $model = CrisisEvent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ai_session_id' => null,
            'student_id' => User::factory(),
            'detected_at' => now(),
            'trigger_source' => CrisisTriggerSource::Text,
            'category' => CrisisCategory::SevereDistress,
            'confidence' => fake()->randomFloat(2, 0.5, 1),
            'transcript_fragment' => fake()->sentence(),
            'action_taken' => CrisisAction::SessionPaused,
            'parent_notified_at' => null,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'review_verdict' => null,
            'notes' => null,
        ];
    }
}

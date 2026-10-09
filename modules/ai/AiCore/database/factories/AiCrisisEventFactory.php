<?php

declare(strict_types=1);

namespace AiCore\Database\Factories;

use AiCore\Domain\Models\AiCrisisEvent;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AiCrisisEvent> */
final class AiCrisisEventFactory extends Factory
{
    protected $model = AiCrisisEvent::class;

    public function definition(): array
    {
        return [
            'student_id' => User::factory(),
            'trigger_source' => 'chat_prescreen',
            'category' => 'self_harm',
            'action_taken' => 'notify_staff',
        ];
    }
}

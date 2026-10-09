<?php

declare(strict_types=1);

namespace AiCore\Database\Factories;

use Illuminate\Support\Str;
use AiCore\Domain\Models\AiCrisisEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AiCrisisEvent> */
final class AiCrisisEventFactory extends Factory
{
    protected $model = AiCrisisEvent::class;

    public function definition(): array
    {
        return [
            'student_id' => (string) Str::uuid7(),
            'trigger_source' => 'chat_prescreen',
            'category' => 'self_harm',
            'action_taken' => 'notify_staff',
        ];
    }
}

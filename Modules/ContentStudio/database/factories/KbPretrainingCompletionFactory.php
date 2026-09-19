<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<KbPretrainingCompletion> */
final class KbPretrainingCompletionFactory extends Factory
{
    protected $model = KbPretrainingCompletion::class;

    public function definition(): array
    {
        return [
            'student_id' => User::factory(),
            'topic_id' => KbTopic::factory(),
            'video_ref' => null,
            'completed_at' => now(),
        ];
    }
}

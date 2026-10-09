<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<KbPretrainingCompletion> */
final class KbPretrainingCompletionFactory extends Factory
{
    protected $model = KbPretrainingCompletion::class;

    public function definition(): array
    {
        return [
            'student_id' => (string) Str::uuid7(),
            'topic_id' => KbTopic::factory(),
            'video_ref' => null,
            'completed_at' => now(),
        ];
    }
}

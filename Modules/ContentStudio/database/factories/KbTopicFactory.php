<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<KbTopic> */
final class KbTopicFactory extends Factory
{
    protected $model = KbTopic::class;

    public function definition(): array
    {
        return [
            'topic_key' => 'topic.'.fake()->unique()->lexify('????????'),
            'title' => fake()->sentence(3),
            'is_active' => true,
        ];
    }
}

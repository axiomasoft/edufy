<?php

declare(strict_types=1);

namespace AiCore\Database\Factories;

use AiCore\Domain\Models\KnowledgeMapEntry;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\Discipline;

/** @extends Factory<KnowledgeMapEntry> */
final class KnowledgeMapEntryFactory extends Factory
{
    protected $model = KnowledgeMapEntry::class;

    public function definition(): array
    {
        return [
            'student_id' => User::factory(),
            'discipline_id' => Discipline::factory(),
            'topic' => fake()->unique()->words(asText: true),
            'subtopic' => null,
            'mastery' => fake()->randomFloat(nbMaxDecimals: 2, min: 0, max: 1),
            'sessions_count' => fake()->numberBetween(1, 20),
            'error_count' => fake()->numberBetween(0, 5),
            'error_patterns' => ['spelling' => 2],
            'last_practiced_at' => now(),
        ];
    }
}

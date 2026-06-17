<?php

declare(strict_types=1);

namespace Database\Factories\Identity;

use App\Models\Education\Discipline;
use App\Models\Identity\KnowledgeMap;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KnowledgeMap>
 */
class KnowledgeMapFactory extends Factory
{
    protected $model = KnowledgeMap::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_id' => User::factory(),
            'discipline_id' => Discipline::factory(),
            'topic' => fake()->unique()->slug(2),
            'subtopic' => fake()->optional()->slug(1),
            'mastery' => fake()->randomFloat(2, 0, 1),
            'sessions_count' => fake()->numberBetween(0, 20),
            'error_count' => fake()->numberBetween(0, 10),
            'error_patterns' => ['arithmetic' => 3, 'sign_error' => 1],
            'last_practiced_at' => null,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Database\Factories\AI;

use App\Enums\AI\EmbeddingType;
use App\Models\AI\Embedding;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Embedding>
 */
class EmbeddingFactory extends Factory
{
    protected $model = Embedding::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'embeddable_type' => User::class,
            'embeddable_id' => User::factory(),
            'embedding_type' => fake()->randomElement(EmbeddingType::cases()),
            'vector_id' => fake()->uuid(),
            'dimensions' => 1536,
            'embedding_version' => 'text-embedding-3-small',
        ];
    }
}

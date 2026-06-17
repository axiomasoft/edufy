<?php

declare(strict_types=1);

namespace Database\Factories\Library;

use App\Enums\Library\ChunkType;
use App\Models\Education\Material;
use App\Models\Library\MaterialEmbedding;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MaterialEmbedding>
 */
class MaterialEmbeddingFactory extends Factory
{
    protected $model = MaterialEmbedding::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'material_id' => Material::factory(),
            'textbook_page_id' => null,
            'chunk_type' => fake()->randomElement(ChunkType::cases()),
            'chunk_ref' => fake()->bothify('chunk-####'),
            'content_text' => fake()->paragraph(),
            // pgvector-литерал: '[v1,v2,...,v1536]'. Размерность фиксирована (1536).
            'embedding' => '['.implode(',', array_map(
                static fn (): float => fake()->randomFloat(6, -1, 1),
                range(1, 1536),
            )).']',
            'embedding_model' => 'text-embedding-3-small',
            'language' => 'ru',
        ];
    }
}

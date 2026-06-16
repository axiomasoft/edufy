<?php

declare(strict_types=1);

namespace App\Models\AI;

use App\Enums\AI\EmbeddingType;
use Database\Factories\AI\EmbeddingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Reference to a vector stored in the vector DB: which model owns it, embedding
 * type, external point id, dimensions and the embedding model version. The vector
 * itself lives in the vector store; this row is the relational anchor.
 */
#[Table(name: 'embeddings')]
#[Fillable(['embeddable_type', 'embeddable_id', 'embedding_type', 'vector_id', 'dimensions', 'embedding_version'])]
final class Embedding extends Model
{
    /** @use HasFactory<EmbeddingFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'embedding_type' => EmbeddingType::class,
            'dimensions' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /**
     * The model this embedding was generated from.
     *
     * @return MorphTo<Model, $this>
     */
    public function embeddable(): MorphTo
    {
        return $this->morphTo();
    }
}

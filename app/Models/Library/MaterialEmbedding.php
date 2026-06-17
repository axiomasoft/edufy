<?php

declare(strict_types=1);

namespace App\Models\Library;

use App\Enums\Library\ChunkType;
use App\Models\Education\Material;
use Database\Factories\Library\MaterialEmbeddingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Семантический эмбеддинг фрагмента учебного материала для поиска по сходству. В отличие от
 * полиморфной App\Models\AI\Embedding (якорь во внешний vector store), здесь сам вектор хранится
 * в PostgreSQL через pgvector (колонка embedding типа vector). Поиск идёт SQL-оператором
 * сходства (embedding <=> :query), поэтому колонка не кастуется в PHP-массив.
 */
#[Table(name: 'lib_embeddings')]
#[Fillable([
    'material_id', 'textbook_page_id', 'chunk_type', 'chunk_ref',
    'content_text', 'embedding', 'embedding_model', 'language',
])]
final class MaterialEmbedding extends Model
{
    /** @use HasFactory<MaterialEmbeddingFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'chunk_type' => ChunkType::class,
        ];
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /**
     * @return BelongsTo<TextbookPage, $this>
     */
    public function textbookPage(): BelongsTo
    {
        return $this->belongsTo(TextbookPage::class);
    }
}

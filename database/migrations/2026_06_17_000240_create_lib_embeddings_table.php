<?php

declare(strict_types=1);

use App\Models\Education\Material;
use App\Models\Library\MaterialEmbedding;
use App\Models\Library\TextbookPage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('material_id')
                ->index()
                ->constrained(table: (new Material)->getTable())
                ->cascadeOnDelete();
            $table->foreignUuid('textbook_page_id')
                ->nullable()
                ->index()
                ->constrained(table: (new TextbookPage)->getTable())
                ->nullOnDelete();
            $table->string('chunk_type', 30);
            $table->string('chunk_ref', 120)->nullable();
            $table->text('content_text');
            // pgvector: сам вектор хранится в PostgreSQL. Размерность 1536 — под text-embedding-3-*.
            $table->vector('embedding', 1536);
            $table->string('embedding_model', 100);
            $table->string('language', 10);
            $table->timestamps();

            // HNSW-индекс по косинусному расстоянию для поиска похожих фрагментов.
            $table->vectorIndex('embedding', 'lib_embeddings_embedding_hnsw');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new MaterialEmbedding)->getTable();
    }
};

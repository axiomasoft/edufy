<?php

declare(strict_types=1);

use App\Models\Library\DigitalTextbook;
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
            $table->foreignUuid('digital_textbook_id')
                ->index()
                ->constrained(table: (new DigitalTextbook)->getTable())
                ->cascadeOnDelete();
            $table->integer('page_number');
            $table->text('content_text')->nullable();
            $table->jsonb('content_json')->nullable();
            $table->jsonb('tasks')->nullable();
            // topics хранятся как jsonb-массив (в Blueprint нет нативного text[]); поиск идёт
            // через pgvector по lib_embeddings, topics — вспомогательная разметка.
            $table->jsonb('topics')->nullable();
            $table->string('section_title')->nullable();
            $table->boolean('has_formulas')->default(false);
            $table->boolean('has_figures')->default(false);
            $table->float('confidence_score')->nullable();
            $table->timestamp('created_at')->nullable();

            // Основной паттерн доступа: страница по номеру внутри учебника.
            $table->unique(['digital_textbook_id', 'page_number'], 'lib_pages_textbook_page_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new TextbookPage)->getTable();
    }
};

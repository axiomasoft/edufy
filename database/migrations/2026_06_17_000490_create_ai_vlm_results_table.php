<?php

declare(strict_types=1);

use App\Models\AI\Session;
use App\Models\AI\VlmResult;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('ai_session_id')
                ->index()
                ->constrained(table: (new Session)->getTable())->cascadeOnDelete();
            $table->timestamp('triggered_at')->useCurrent();
            $table->string('trigger_type', 30);
            // Хранится только хэш скриншота, не само изображение.
            $table->string('image_hash', 64)->nullable();
            $table->text('recognized_text')->nullable();
            $table->text('current_step')->nullable();
            $table->smallInteger('progress_percent')->nullable();
            $table->jsonb('errors')->nullable();
            $table->string('hint_type', 20)->nullable();
            $table->string('pedagogy_tag', 50)->nullable();
            $table->float('vlm_confidence')->nullable();
            $table->integer('vlm_latency_ms')->nullable();
            $table->jsonb('raw_response')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new VlmResult)->getTable();
    }
};

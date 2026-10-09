<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('ai_session_id')->constrained(table: 'ai_sessions')->cascadeOnDelete();
            $table->timestampTz('triggered_at')->useCurrent();
            $table->string('trigger_type', 30);
            $table->string('image_hash', 64)->nullable();
            $table->text('recognized_text')->nullable();
            $table->text('current_step')->nullable();
            $table->unsignedSmallInteger('progress_percent')->nullable();
            $table->jsonb('errors')->nullable();
            $table->string('hint_type', 20)->nullable();
            $table->string('pedagogy_tag', 50)->nullable();
            $table->decimal('vlm_confidence', total: 8, places: 4)->nullable();
            $table->integer('vlm_latency_ms')->nullable();
            $table->jsonb('raw_response')->nullable();
            $table->timestampTz('created_at')->nullable()->useCurrent();
            $table->index('ai_session_id', 'ai_vlm_results_session_idx');
        });
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return 'ai_vlm_results';
    }
};

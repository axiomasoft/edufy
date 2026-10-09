<?php

declare(strict_types=1);

use AiCore\Domain\Models\KnowledgeMapEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->foreignUuid('kb_topic_id')
                ->nullable()
                ->constrained(table: 'kb_topics')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropConstrainedForeignId('kb_topic_id');
        });
    }

    private function table(): string
    {
        return (new KnowledgeMapEntry)->getTable();
    }
};

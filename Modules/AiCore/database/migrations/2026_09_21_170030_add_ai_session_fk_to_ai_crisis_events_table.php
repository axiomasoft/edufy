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
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->foreignUuid('ai_session_id')
                ->nullable()
                ->after('ai_task_id')
                ->constrained(table: 'ai_sessions')
                ->nullOnDelete();
            $table->index('ai_session_id', 'ai_crisis_events_ai_session_idx');
        });
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropConstrainedForeignId('ai_session_id');
        });
    }

    private function table(): string
    {
        return 'ai_crisis_events';
    }
};

<?php

declare(strict_types=1);

use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('student_id');
            $table->foreignUuid('discipline_id');
            $table->string('topic', 100);
            $table->string('subtopic', 100)->nullable();
            $table->float('mastery')->default(0);
            $table->integer('sessions_count')->default(0);
            $table->integer('error_count')->default(0);
            $table->jsonb('error_patterns')->nullable();
            $table->timestampTz('last_practiced_at')->nullable();
            $table->timestampsTz();
            $table->index(['student_id', 'discipline_id'], 'idt_knowledge_map_student_discipline_idx');
        });

        DB::statement(<<<SQL
            ALTER TABLE {$this->table()} ADD CONSTRAINT idt_km_topic_unique
                UNIQUE NULLS NOT DISTINCT (student_id, discipline_id, topic, subtopic)
            SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new KnowledgeMapEntry)->getTable();
    }
};

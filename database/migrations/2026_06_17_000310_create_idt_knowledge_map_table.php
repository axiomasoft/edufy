<?php

declare(strict_types=1);

use App\Models\Education\Discipline;
use App\Models\Identity\KnowledgeMap;
use App\Models\User\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('student_id')
                ->index()
                ->constrained(table: (new User)->getTable())->cascadeOnDelete();
            $table->foreignUuid('discipline_id')
                ->index()
                ->constrained(table: (new Discipline)->getTable())->cascadeOnDelete();
            $table->string('topic', 100);
            $table->string('subtopic', 100)->nullable();
            $table->float('mastery')->default(0);
            $table->integer('sessions_count')->default(0);
            $table->integer('error_count')->default(0);
            $table->jsonb('error_patterns')->nullable();
            $table->timestamp('last_practiced_at')->nullable();
            $table->timestamps();
        });

        // Уникальность темы с nullable subtopic — через функциональный индекс (COALESCE).
        DB::statement(
            'CREATE UNIQUE INDEX idt_km_topic_unique ON '.$this->table().
            " (student_id, discipline_id, topic, COALESCE(subtopic, ''))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new KnowledgeMap)->getTable();
    }
};

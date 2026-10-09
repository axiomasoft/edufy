<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\KnowledgeMapEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        $knowledge = (new KnowledgeMapEntry)->getTable();
        Schema::table($knowledge, fn (Blueprint $table) => $table->uuid('source_school_id')->nullable()->index());
        DB::statement("ALTER TABLE {$knowledge} DROP CONSTRAINT idt_km_topic_unique");
        DB::statement("ALTER TABLE {$knowledge} ADD CONSTRAINT idt_km_topic_unique UNIQUE NULLS NOT DISTINCT (student_id, source_school_id, discipline_id, topic, subtopic)");
        $columns = function (Blueprint $table): void {
            $table->boolean('excluded_from_aggregate')->default(false);
            $table->timestampTz('tombstoned_at')->nullable();
        };
        Schema::table((new KnowledgeMapEntry)->getTable(), $columns);
        Schema::table((new AiRecommendation)->getTable(), $columns);
        Schema::table((new AiLessonSummary)->getTable(), $columns);
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        $columns = fn (Blueprint $table) => $table->dropColumn(['excluded_from_aggregate', 'tombstoned_at']);
        Schema::table((new KnowledgeMapEntry)->getTable(), $columns);
        Schema::table((new AiRecommendation)->getTable(), $columns);
        Schema::table((new AiLessonSummary)->getTable(), $columns);
        $knowledge = (new KnowledgeMapEntry)->getTable();
        DB::statement("ALTER TABLE {$knowledge} DROP CONSTRAINT idt_km_topic_unique");
        Schema::table($knowledge, fn (Blueprint $table) => $table->dropColumn('source_school_id'));
        DB::statement("ALTER TABLE {$knowledge} ADD CONSTRAINT idt_km_topic_unique UNIQUE NULLS NOT DISTINCT (student_id, discipline_id, topic, subtopic)");
    }
};

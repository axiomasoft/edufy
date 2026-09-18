<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use Analytics\Domain\Models\ParentDigest;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('parent_id')->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('student_id')->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('school_id')->nullable()->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->timestampTz('last_mark_at')->nullable();
            $table->integer('unread_summaries_count')->default(0);
            $table->integer('open_disputes_count')->default(0);
            $table->integer('pending_homework_count')->default(0);
            $table->foreignUuid('latest_summary_id')->nullable()->constrained(table: (new AiLessonSummary)->getTable())->restrictOnDelete();
            $table->foreignUuid('latest_recommendation_id')->nullable()->constrained(table: (new AiRecommendation)->getTable())->restrictOnDelete();
            $table->timestampTz('updated_at');
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT jrn_parent_digest_scope_uniq UNIQUE NULLS NOT DISTINCT (parent_id, student_id, school_id)");
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ParentDigest)->getTable();
    }
};

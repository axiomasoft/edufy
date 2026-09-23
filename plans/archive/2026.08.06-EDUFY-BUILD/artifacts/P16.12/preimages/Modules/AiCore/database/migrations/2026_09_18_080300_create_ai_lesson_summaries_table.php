<?php

declare(strict_types=1);

use AiCore\Domain\Enums\SummaryVisibility;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiTask;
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
            $table->foreignUuid('school_id')->nullable()->index()->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->foreignUuid('student_id')->constrained(table: 'users')->restrictOnDelete();
            $table->uuid('lesson_id')->nullable();
            $table->foreignUuid('class_session_id')->nullable()->constrained(table: 'jrn_class_sessions')->nullOnDelete();
            $table->string('audience', 10);
            $table->text('summary');
            $table->jsonb('highlights')->nullable();
            $table->jsonb('concerns')->nullable();
            $table->foreignUuid('ai_task_id')->constrained(table: (new AiTask)->getTable())->restrictOnDelete();
            $table->string('visibility_status', 10)->default(SummaryVisibility::Published->value);
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('viewed_at')->nullable();
            $table->timestampsTz();
            $table->index(['student_id', 'created_at'], 'ai_lesson_summaries_student_created_idx');
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_lesson_summaries_audience_domain CHECK (audience IN ('parent','student','teacher'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_lesson_summaries_visibility_domain CHECK (visibility_status IN ({$this->enumValues(SummaryVisibility::cases())}))");
    }

    public function down(): void
    {
        if (Schema::hasTable('jrn_parent_digest')) {
            DB::statement('ALTER TABLE jrn_parent_digest DROP CONSTRAINT IF EXISTS jrn_parent_digest_latest_summary_id_foreign');
        }
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new AiLessonSummary)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};

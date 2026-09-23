<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jrn_submissions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: 'org_schools')->restrictOnDelete();
            $table->foreignUuid('assignment_id')->constrained(table: 'lsn_assignments')->restrictOnDelete();
            $table->foreignUuid('student_id')->constrained(table: 'users')->restrictOnDelete();
            $table->smallInteger('attempt')->default(1);
            $table->string('status', 20)->default('assigned');
            $table->timestampTz('submitted_at')->nullable();
            $table->text('content_text')->nullable();
            $table->jsonb('answers')->nullable();
            $table->uuid('ai_task_id')->nullable();
            $table->jsonb('ai_feedback')->nullable();
            $table->string('ai_suggested_value', 10)->nullable();
            $table->float('ai_confidence')->nullable();
            $table->text('teacher_feedback')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->uuid('mark_id')->nullable();
            $table->timestampsTz();
            $table->unique(['assignment_id', 'student_id', 'attempt'], 'jrn_submissions_attempt_uniq');
            $table->index(['student_id', 'status']);
            $table->index(['assignment_id', 'status']);
        });
        DB::statement("ALTER TABLE jrn_submissions ADD CONSTRAINT jrn_submissions_status_domain CHECK (status IN ('assigned', 'submitted', 'ai_checked', 'teacher_reviewed', 'returned', 'late'))");
        DB::statement('ALTER TABLE jrn_submissions ADD CONSTRAINT jrn_submissions_attempt_positive CHECK (attempt > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('jrn_submissions');
    }
};

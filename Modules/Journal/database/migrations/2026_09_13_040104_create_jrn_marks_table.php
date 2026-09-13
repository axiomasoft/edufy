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
        Schema::create('jrn_marks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: 'org_schools')->restrictOnDelete();
            $table->foreignUuid('student_id')->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('class_subject_id')->constrained(table: 'idt_class_subjects')->restrictOnDelete();
            $table->foreignUuid('class_session_id')->nullable()->constrained(table: 'jrn_class_sessions')->restrictOnDelete();
            $table->foreignUuid('assignment_id')->nullable()->constrained(table: 'lsn_assignments')->restrictOnDelete();
            $table->uuid('submission_id')->nullable();
            $table->foreignUuid('term_id')->nullable()->constrained(table: 'org_terms')->restrictOnDelete();
            $table->string('mark_kind', 20);
            $table->string('value', 10);
            $table->decimal('numeric_value', total: 6, places: 2)->nullable();
            $table->foreignUuid('scale_id')->constrained(table: 'jrn_grade_scales')->restrictOnDelete();
            $table->foreignUuid('category_id')->nullable()->constrained(table: 'jrn_grade_categories')->restrictOnDelete();
            $table->decimal('weight', total: 5, places: 2)->default(1);
            $table->string('comment')->nullable();
            $table->foreignUuid('graded_by')->constrained(table: 'users')->restrictOnDelete();
            $table->string('source', 12)->default('manual');
            $table->uuid('ai_task_id')->nullable();
            $table->uuid('corrects_mark_id')->nullable();
            $table->timestampsTz();
            $table->index(['school_id', 'class_subject_id', 'term_id', 'student_id'], 'jrn_marks_school_subject_term_student_idx');
            $table->index(['school_id', 'created_at'], 'jrn_marks_school_created_idx');
            $table->index(['student_id', 'class_subject_id', 'term_id'], 'jrn_marks_student_subject_term_idx');
            $table->index('class_session_id', 'jrn_marks_class_session_idx');
        });
        DB::statement("ALTER TABLE jrn_marks ADD CONSTRAINT jrn_marks_kind_domain CHECK (mark_kind IN ('current', 'homework', 'test', 'quiz', 'term', 'year', 'exam'))");
        DB::statement("ALTER TABLE jrn_marks ADD CONSTRAINT jrn_marks_source_domain CHECK (source IN ('manual', 'ai_confirmed'))");
        DB::statement('ALTER TABLE jrn_marks ADD CONSTRAINT jrn_marks_corrects_mark_id_foreign FOREIGN KEY (corrects_mark_id) REFERENCES jrn_marks (id) ON DELETE RESTRICT');
        DB::statement('CREATE UNIQUE INDEX jrn_marks_corrects_mark_uniq ON jrn_marks (corrects_mark_id) WHERE corrects_mark_id IS NOT NULL');
        DB::statement("CREATE UNIQUE INDEX jrn_marks_terminal_slot_uniq ON jrn_marks (student_id, class_subject_id, term_id, mark_kind) WHERE mark_kind IN ('term', 'year', 'exam')");
    }

    public function down(): void
    {
        Schema::dropIfExists('jrn_marks');
    }
};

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
        Schema::create('jrn_academic_debts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: 'org_schools')->restrictOnDelete();
            $table->foreignUuid('student_id')->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('class_subject_id')->constrained(table: 'idt_class_subjects')->restrictOnDelete();
            $table->foreignUuid('academic_year_id')->constrained(table: 'org_academic_years')->restrictOnDelete();
            $table->foreignUuid('term_id')->nullable()->constrained(table: 'org_terms')->restrictOnDelete();
            $table->foreignUuid('origin_mark_id')->nullable()->constrained(table: 'jrn_marks')->restrictOnDelete();
            $table->date('opened_on');
            $table->date('deadline_on');
            $table->string('status', 20)->default('open');
            $table->string('resolution', 20)->nullable();
            $table->date('resolved_on')->nullable();
            $table->unsignedSmallInteger('attempts_used')->default(0);
            $table->foreignUuid('created_by')->constrained(table: 'users')->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['school_id', 'status'], 'jrn_academic_debts_school_status_idx');
            $table->index(['student_id', 'status'], 'jrn_academic_debts_student_status_idx');
        });

        DB::statement('ALTER TABLE jrn_academic_debts ADD CONSTRAINT jrn_academic_debts_scope_uniq UNIQUE NULLS NOT DISTINCT (student_id, class_subject_id, academic_year_id, term_id)');
        DB::statement("CREATE INDEX jrn_academic_debts_deadline_idx ON jrn_academic_debts (deadline_on) WHERE status = 'open'");
        DB::statement("ALTER TABLE jrn_academic_debts ADD CONSTRAINT jrn_academic_debts_status_domain CHECK (status IN ('open','liquidated','expired','cancelled')), ADD CONSTRAINT jrn_academic_debts_resolution_domain CHECK (resolution IS NULL OR resolution IN ('repeat_year','adapted_program','individual_plan')), ADD CONSTRAINT jrn_academic_debts_resolution_scope CHECK (resolution IS NULL OR status = 'expired'), ADD CONSTRAINT jrn_academic_debts_expired_has_resolution CHECK (status <> 'expired' OR resolution IS NOT NULL), ADD CONSTRAINT jrn_academic_debts_state_sync CHECK ((status <> 'open') = (resolved_on IS NOT NULL)), ADD CONSTRAINT jrn_academic_debts_deadline_order CHECK (deadline_on > opened_on), ADD CONSTRAINT jrn_academic_debts_attempts_range CHECK (attempts_used BETWEEN 0 AND 2)");
    }

    public function down(): void
    {
        Schema::dropIfExists('jrn_academic_debts');
    }
};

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
        Schema::create('jrn_gia_admissions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: 'org_schools')->restrictOnDelete();
            $table->foreignUuid('student_id')->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('academic_year_id')->constrained(table: 'org_academic_years')->restrictOnDelete();
            $table->string('level', 20);
            $table->string('status', 20)->default('pending');
            $table->boolean('no_academic_debt')->default(false);
            $table->boolean('curriculum_completed')->default(false);
            $table->boolean('annual_marks_ok')->default(false);
            $table->string('entrance_test_kind', 20)->nullable();
            $table->string('entrance_test_result', 10)->nullable();
            $table->date('decided_on')->nullable();
            $table->foreignUuid('order_id')->nullable()->constrained(table: 'idt_enrollment_orders')->restrictOnDelete();
            $table->string('comment', 200)->nullable();
            $table->timestampsTz();
            $table->unique(['student_id', 'academic_year_id', 'level'], 'jrn_gia_admissions_uniq');
            $table->index(['school_id', 'academic_year_id', 'status'], 'jrn_gia_admissions_school_status_idx');
        });

        DB::statement("ALTER TABLE jrn_gia_admissions ADD CONSTRAINT jrn_gia_admissions_level_domain CHECK (level IN ('basic_general','secondary_general')), ADD CONSTRAINT jrn_gia_admissions_status_domain CHECK (status IN ('pending','admitted','refused')), ADD CONSTRAINT jrn_gia_admissions_test_kind_domain CHECK (entrance_test_kind IS NULL OR entrance_test_kind IN ('final_interview','final_essay')), ADD CONSTRAINT jrn_gia_admissions_test_result_domain CHECK (entrance_test_result IS NULL OR entrance_test_result IN ('pass','fail','retake')), ADD CONSTRAINT jrn_gia_admissions_test_kind_by_level CHECK (entrance_test_kind IS NULL OR (level = 'basic_general' AND entrance_test_kind = 'final_interview') OR (level = 'secondary_general' AND entrance_test_kind = 'final_essay')), ADD CONSTRAINT jrn_gia_admissions_prerequisites CHECK (status <> 'admitted' OR (no_academic_debt AND curriculum_completed AND annual_marks_ok AND entrance_test_result = 'pass')), ADD CONSTRAINT jrn_gia_admissions_decided_sync CHECK ((status = 'pending') = (decided_on IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('jrn_gia_admissions');
    }
};

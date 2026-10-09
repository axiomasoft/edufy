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
        Schema::create('idt_school_enrollments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('student_id')->index();
            $table->uuid('school_id')->index();
            $table->string('status', 20)->default('active');
            $table->string('education_form', 20)->default('full_time');
            $table->string('entry_basis', 30)->default('initial');
            $table->date('enrolled_at');
            $table->string('exit_basis', 30)->nullable();
            $table->date('left_at')->nullable();
            $table->timestampsTz();
            $table->foreign('student_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('school_id')->references('id')->on('org_schools')->restrictOnDelete();
        });
        DB::statement("CREATE UNIQUE INDEX idt_school_enrollments_active_uniq ON idt_school_enrollments (student_id, school_id) WHERE status IN ('active','academic_leave')");
        DB::statement("ALTER TABLE idt_school_enrollments ADD CONSTRAINT idt_school_enrollments_status_domain CHECK (status IN ('active','academic_leave','left'))");
        DB::statement("ALTER TABLE idt_school_enrollments ADD CONSTRAINT idt_school_enrollments_state_sync CHECK ((status = 'left') = (left_at IS NOT NULL))");
        DB::statement("ALTER TABLE idt_school_enrollments ADD CONSTRAINT idt_school_enrollments_entry_basis_domain CHECK (entry_basis IN ('initial','transfer_in','re_enrollment'))");
        DB::statement("ALTER TABLE idt_school_enrollments ADD CONSTRAINT idt_school_enrollments_exit_basis_domain CHECK (exit_basis IS NULL OR exit_basis IN ('transfer','graduation','parent_decision','family_education','unknown','other','school_decision'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('idt_school_enrollments');
    }
};

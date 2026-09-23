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
        Schema::create('idt_student_enrollments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('student_id')->index();
            $table->uuid('class_id')->index();
            $table->uuid('school_id')->index();
            $table->date('enrolled_at');
            $table->date('left_at')->nullable();
            $table->string('left_reason', 30)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->foreign('student_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('class_id')->references('id')->on('org_classes')->restrictOnDelete();
            $table->foreign('school_id')->references('id')->on('org_schools')->restrictOnDelete();
        });
        DB::statement('CREATE UNIQUE INDEX idt_enrollments_student_class_active_uniq ON idt_student_enrollments (student_id, class_id) WHERE is_active = true');
        DB::statement('CREATE UNIQUE INDEX idt_enrollments_student_school_active_uniq ON idt_student_enrollments (student_id, school_id) WHERE is_active = true');
        DB::statement('ALTER TABLE idt_student_enrollments ADD CONSTRAINT idt_student_enrollments_state_sync CHECK (is_active = (left_at IS NULL))');
        DB::statement("ALTER TABLE idt_student_enrollments ADD CONSTRAINT idt_student_enrollments_left_reason_domain CHECK (left_reason IS NULL OR left_reason IN ('year_end','class_transfer','school_transfer','academic_leave','withdrawal','attestation_end','graduation','form_change'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('idt_student_enrollments');
    }
};

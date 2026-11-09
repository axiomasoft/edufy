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
        Schema::table('idt_student_enrollments', function (Blueprint $table): void {
            $table->boolean('conditional_promotion')->default(false);
        });

        DB::statement("ALTER TABLE idt_student_enrollments DROP CONSTRAINT idt_student_enrollments_left_reason_domain, ADD CONSTRAINT idt_student_enrollments_left_reason_domain CHECK (left_reason IS NULL OR left_reason IN ('year_end','class_transfer','school_transfer','academic_leave','withdrawal','attestation_end','graduation','form_change','debt_not_liquidated'))");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE idt_student_enrollments DROP CONSTRAINT idt_student_enrollments_left_reason_domain, ADD CONSTRAINT idt_student_enrollments_left_reason_domain CHECK (left_reason IS NULL OR left_reason IN ('year_end','class_transfer','school_transfer','academic_leave','withdrawal','attestation_end','graduation','form_change'))");

        Schema::table('idt_student_enrollments', function (Blueprint $table): void {
            $table->dropColumn('conditional_promotion');
        });
    }
};

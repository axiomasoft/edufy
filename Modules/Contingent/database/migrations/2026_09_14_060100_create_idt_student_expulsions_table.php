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
        Schema::create('idt_student_expulsions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->string('status', 20)->default('requested');
            $table->uuid('student_id')->index();
            $table->uuid('enrollment_id');
            $table->string('basis_hint', 30);
            $table->uuid('initiated_by');
            $table->string('reason', 200)->nullable();
            $table->timestampTz('requested_at');
            $table->timestampTz('resolved_at')->nullable();
            $table->foreign('student_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('enrollment_id')->references('id')->on('idt_school_enrollments')->restrictOnDelete();
            $table->foreign('initiated_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->foreign('school_id')->references('id')->on('org_schools')->restrictOnDelete();
            $table->index(['school_id', 'status']);
        });
        DB::statement("ALTER TABLE idt_student_expulsions ADD CONSTRAINT idt_student_expulsions_status_domain CHECK (status IN ('requested','in_review','approved','expelled','cancelled'))");
        DB::statement("ALTER TABLE idt_student_expulsions ADD CONSTRAINT idt_student_expulsions_basis_domain CHECK (basis_hint IN ('graduation','parent_decision','family_education','unknown','other','school_decision'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('idt_student_expulsions');
    }
};

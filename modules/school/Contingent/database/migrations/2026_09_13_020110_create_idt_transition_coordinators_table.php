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
        Schema::create('idt_student_transfers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('student_id')->index();
            $table->uuid('from_school_id')->nullable()->index();
            $table->uuid('to_school_id')->nullable()->index();
            $table->uuid('from_enrollment_id')->nullable()->index();
            $table->uuid('to_enrollment_id')->nullable()->index();
            $table->string('status', 30)->default('draft');
            $table->uuid('initiated_by');
            $table->string('reason', 200)->nullable();
            $table->timestampTz('requested_at');
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();
            $table->foreign('student_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('from_school_id')->references('id')->on('org_schools')->restrictOnDelete();
            $table->foreign('to_school_id')->references('id')->on('org_schools')->restrictOnDelete();
            $table->foreign('from_enrollment_id')->references('id')->on('idt_school_enrollments')->restrictOnDelete();
            $table->foreign('to_enrollment_id')->references('id')->on('idt_school_enrollments')->restrictOnDelete();
            $table->foreign('initiated_by')->references('id')->on('users')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE idt_student_transfers ADD CONSTRAINT idt_student_transfers_status_domain CHECK (status IN ('draft','pending_donor','pending_recipient','approved','completed','cancelled'))");

    }

    public function down(): void
    {
        Schema::dropIfExists('idt_student_transfers');
    }
};

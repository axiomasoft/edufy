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
        Schema::create('idt_staff_verifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->string('status', 20)->default('submitted');
            $table->uuid('school_staff_id');
            $table->string('request_id', 60)->nullable();
            $table->string('case_id', 60)->nullable();
            $table->uuid('reviewed_by')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->uuid('reused_from_verification_id')->nullable();
            $table->jsonb('documents')->nullable();
            $table->foreign('school_staff_id')->references('id')->on('idt_school_staff')->restrictOnDelete();
            $table->foreign('reviewed_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->foreign('school_id')->references('id')->on('org_schools')->restrictOnDelete();
            $table->index(['school_id', 'status']);
        });
        Schema::table('idt_staff_verifications', function (Blueprint $table): void {
            $table->foreign('reused_from_verification_id')->references('id')->on('idt_staff_verifications')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE idt_staff_verifications ADD CONSTRAINT idt_staff_verifications_status_domain CHECK (status IN ('submitted','prescreen','prescreen_hold','in_review','changes_requested','approved','rejected','withdrawn'))");
        DB::statement("CREATE UNIQUE INDEX idt_staff_verifications_open_uniq ON idt_staff_verifications (school_staff_id) WHERE status NOT IN ('approved','rejected','withdrawn')");
    }

    public function down(): void
    {
        Schema::dropIfExists('idt_staff_verifications');
    }
};

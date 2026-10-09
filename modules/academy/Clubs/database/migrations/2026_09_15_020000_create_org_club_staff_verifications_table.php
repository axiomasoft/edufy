<?php

declare(strict_types=1);

use Clubs\Infrastructure\Composition\AcademyAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        AcademyAdmission::require('academy.migrations.cross_owner_fk');
        Schema::create('org_club_staff_verifications', function (Blueprint $table): void {
            $table->uuid('id');
            // The self-reference must be emitted after its referenced primary key.
            $table->primary('id');
            $table->foreignUuid('club_staff_id')->constrained(table: 'org_club_staff')->restrictOnDelete();
            $table->foreignUuid('school_id')->nullable()->constrained(table: 'org_schools')->nullOnDelete();
            $table->string('status', 20)->default('submitted');
            $table->jsonb('documents')->nullable();
            $table->string('request_id', 60)->nullable();
            $table->string('case_id', 60)->nullable();
            $table->text('prescreen_content')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->text('review_notes')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->foreignUuid('reused_from_verification_id')->nullable()->constrained(table: 'org_club_staff_verifications')->restrictOnDelete();
            $table->foreignUuid('reused_from_staff_verification_id')->nullable()->constrained(table: 'idt_staff_verifications')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['id', 'club_staff_id'], 'org_club_vetting_id_staff_unique');
            $table->index(['club_staff_id', 'status']);
            $table->index(['school_id', 'status', 'id']);
        });
        DB::statement("ALTER TABLE org_club_staff_verifications ADD CONSTRAINT org_club_vetting_status_domain CHECK (status IN ('submitted','prescreen','prescreen_hold','in_review','changes_requested','approved','rejected','withdrawn'))");
        DB::statement('ALTER TABLE org_club_staff_verifications ADD CONSTRAINT org_club_vetting_one_reuse CHECK (reused_from_verification_id IS NULL OR reused_from_staff_verification_id IS NULL)');
        DB::statement("CREATE UNIQUE INDEX org_club_vetting_open_unique ON org_club_staff_verifications (club_staff_id) WHERE status NOT IN ('approved','rejected','withdrawn')");
    }

    public function down(): void
    {
        AcademyAdmission::require('academy.migrations.cross_owner_fk');
        Schema::dropIfExists('org_club_staff_verifications');
    }
};

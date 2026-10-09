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
        Schema::create('org_school_event_participants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('event_id');
            $table->uuid('user_id');
            $table->string('participant_role', 15);
            $table->uuid('about_student_id')->nullable();
            $table->string('status', 15)->default('invited');
            $table->timestampTz('invited_at')->nullable();
            $table->timestampTz('responded_at')->nullable();
            $table->uuid('marked_by')->nullable();
            $table->timestampsTz();
            $table->foreign('event_id')->references('id')->on('org_school_events')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('about_student_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('marked_by')->references('id')->on('users')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE org_school_event_participants ADD CONSTRAINT org_sep_uniq UNIQUE NULLS NOT DISTINCT (event_id, user_id, about_student_id)');
        DB::statement("ALTER TABLE org_school_event_participants ADD CONSTRAINT org_sep_role_domain CHECK (participant_role IN ('student','parent','staff','guest'))");
        DB::statement("ALTER TABLE org_school_event_participants ADD CONSTRAINT org_sep_status_domain CHECK (status IN ('invited','confirmed','declined','present','absent'))");
        DB::statement("ALTER TABLE org_school_event_participants ADD CONSTRAINT org_sep_about_student CHECK (about_student_id IS NULL OR participant_role = 'parent')");
        DB::statement("ALTER TABLE org_school_event_participants ADD CONSTRAINT org_sep_marked_by CHECK ((status IN ('present','absent')) = (marked_by IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('org_school_event_participants');
    }
};

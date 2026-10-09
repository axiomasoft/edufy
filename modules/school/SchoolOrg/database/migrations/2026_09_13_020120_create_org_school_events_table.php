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
        Schema::create('org_school_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id')->index();
            $table->uuid('academic_year_id')->nullable()->index();
            $table->string('title', 200);
            $table->string('event_kind', 25);
            $table->date('date');
            $table->time('starts_at')->nullable();
            $table->time('ends_at')->nullable();
            $table->uuid('room_id')->nullable()->index();
            $table->string('place', 200)->nullable();
            $table->smallInteger('scope_grade')->nullable();
            $table->uuid('scope_class_id')->nullable()->index();
            $table->uuid('organizer_id');
            $table->string('status', 20)->default('planned');
            $table->timestampsTz();
            $table->foreign('school_id')->references('id')->on('org_schools')->restrictOnDelete();
            $table->foreign('academic_year_id')->references('id')->on('org_academic_years')->restrictOnDelete();
            $table->foreign('room_id')->references('id')->on('org_rooms')->restrictOnDelete();
            $table->foreign('scope_class_id')->references('id')->on('org_classes')->restrictOnDelete();
            $table->foreign('organizer_id')->references('id')->on('users')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE org_school_events ADD CONSTRAINT org_school_events_kind_domain CHECK (event_kind IN ('parent_meeting','assembly','excursion','olympiad','open_day','other'))");
        DB::statement("ALTER TABLE org_school_events ADD CONSTRAINT org_school_events_status_domain CHECK (status IN ('planned','held','cancelled'))");
        DB::statement('ALTER TABLE org_school_events ADD CONSTRAINT org_school_events_time_order CHECK (ends_at IS NULL OR starts_at IS NULL OR ends_at > starts_at)');
        DB::statement('ALTER TABLE org_school_events ADD CONSTRAINT org_school_events_scope_level CHECK (NOT (scope_grade IS NOT NULL AND scope_class_id IS NOT NULL))');
        DB::statement('CREATE INDEX org_school_events_school_date_idx ON org_school_events (school_id, date)');

    }

    public function down(): void
    {
        Schema::dropIfExists('org_school_events');
    }
};

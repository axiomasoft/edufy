<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pub_school_cards', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->uuid('public_ref');
            $table->unsignedInteger('generation')->default(1);
            $table->string('state', 32)->default('pending');
            $table->unsignedBigInteger('max_revision')->default(0);
            $table->unsignedBigInteger('tombstone_revision')->nullable();
            $table->string('cached_display_name', 200)->nullable();
            $table->timestampTz('last_expires_at')->nullable();
            $table->boolean('conflict_quarantined')->default(false);
            $table->boolean('active_generation')->default(true);
            $table->timestampsTz();
            $table->unique(['school_id', 'public_ref', 'generation']);
        });

        Schema::create('pub_school_card_inbox', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->uuid('event_id')->unique();
            $table->uuid('public_ref');
            $table->unsignedBigInteger('revision');
            $table->string('event_name', 80);
            $table->string('payload_sha256', 64);
            $table->string('status', 32);
            $table->timestampsTz();
            $table->index(['school_id', 'public_ref', 'revision']);
        });

        Schema::create('pub_school_card_rebuilds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->unsignedInteger('target_generation');
            $table->string('owner_generation', 64)->nullable();
            $table->unsignedBigInteger('snapshot_fence_revision')->default(0);
            $table->unsignedBigInteger('changes_cursor_revision')->default(0);
            $table->string('last_cursor', 255)->nullable();
            $table->string('status', 32)->default('in_progress');
            $table->unsignedInteger('entries_processed')->default(0);
            $table->timestampsTz();
            $table->index(['school_id', 'target_generation']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pub_school_card_rebuilds');
        Schema::dropIfExists('pub_school_card_inbox');
        Schema::dropIfExists('pub_school_cards');
    }
};

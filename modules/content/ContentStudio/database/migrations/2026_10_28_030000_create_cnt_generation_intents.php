<?php

declare(strict_types=1);

use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Canonical owner: ContentStudio / content. No foreign keys into another service's schema.
return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        Schema::create('cnt_generation_intents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('module_id')->constrained('cnt_modules')->restrictOnDelete();
            $table->uuid('school_id')->index();
            $table->uuid('actor_id');
            $table->char('plan_hash', 64);
            $table->jsonb('plan');
            $table->jsonb('scope_ids');
            $table->text('contexts');
            $table->string('estimate', 40)->nullable();
            $table->string('state', 24)->default('estimating');
            $table->uuid('reservation_id')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
            $table->jsonb('jobs');
            $table->text('result')->nullable();
            $table->timestampsTz();
            $table->unique(['module_id', 'plan_hash'], 'cnt_generation_intents_plan_unique');
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        Schema::dropIfExists('cnt_generation_intents');
    }
};

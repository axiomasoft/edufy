<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Moderation\Domain\Models\PrescreenVerdict;
use Moderation\Infrastructure\Composition\OwnerAdmission;

/**
 * C5.1: the moderation verdict of one product object revision. Moderation keeps request/verdict/revision/policy; the
 * product owner keeps exposure. The unique key makes prescreen.request idempotent per (owner, object, revision, hash,
 * policy); a newer revision or policy is a new row.
 */
return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('moderation.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id')->nullable()->index();
            $table->string('owner', 40);
            $table->string('object_type', 60);
            $table->string('object_id', 64);
            $table->unsignedInteger('object_revision');
            $table->char('content_hash', 64);
            $table->unsignedInteger('policy_version');
            $table->string('source', 10);
            $table->string('verdict', 10);
            $table->string('status', 10)->default('active');
            $table->uuid('held_id')->nullable();
            $table->string('case_id', 40)->nullable();
            $table->jsonb('reasons')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->string('revoke_reason', 255)->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
            $table->unique(['owner', 'object_type', 'object_id', 'object_revision', 'content_hash', 'policy_version'], 'mod_prescreen_verdicts_request_key');
            $table->index(['owner', 'object_type', 'object_id', 'object_revision'], 'mod_prescreen_verdicts_object_idx');
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('moderation.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new PrescreenVerdict)->getTable();
    }
};

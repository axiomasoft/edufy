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
        Schema::create('carrier_outbox', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 80);
            $table->smallInteger('schema_version')->default(1);
            $table->string('owner_module', 40);
            $table->string('actor_type', 10);
            $table->uuid('actor_id')->nullable();
            $table->jsonb('payload');
            $table->timestampTz('occurred_at');
            $table->string('status', 10)->default('pending');
            $table->smallInteger('attempts')->default(0);
            $table->timestampTz('next_attempt_at');
            $table->timestampTz('claimed_at')->nullable();
            $table->string('claimed_by', 60)->nullable();
            $table->text('last_error')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('acknowledged_at')->nullable();
            $table->timestampTz('relayed_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE carrier_outbox ADD CONSTRAINT carrier_outbox_status_chk CHECK (status IN ('pending','delivering','delivered','dead'))");
        DB::statement("ALTER TABLE carrier_outbox ADD CONSTRAINT carrier_outbox_actor_type_chk CHECK (actor_type IN ('user','system','agent'))");
        DB::statement("ALTER TABLE carrier_outbox ADD CONSTRAINT carrier_outbox_actor_sync CHECK ((actor_type = 'system') = (actor_id IS NULL))");
        DB::statement("ALTER TABLE carrier_outbox ADD CONSTRAINT carrier_outbox_delivered_sync CHECK ((status = 'delivered') = (delivered_at IS NOT NULL))");
        DB::statement('ALTER TABLE carrier_outbox ADD CONSTRAINT carrier_outbox_version_chk CHECK (schema_version >= 1)');
        DB::statement('ALTER TABLE carrier_outbox ADD CONSTRAINT carrier_outbox_attempts_chk CHECK (attempts >= 0)');

        Schema::create('carrier_inbox', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('event_id');
            $table->string('consumer_key', 80);
            $table->timestampTz('processed_at');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['event_id', 'consumer_key']);
        });

        Schema::create('carrier_audit', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->uuid('actor_id')->nullable();
            $table->string('actor_role', 40)->nullable();
            $table->string('panel', 40)->nullable();
            $table->uuid('school_id')->nullable();
            $table->string('action', 120);
            $table->string('access_kind', 10);
            $table->string('object_type', 80)->nullable();
            $table->string('object_id', 80)->nullable();
            $table->string('scope_type', 40)->nullable();
            $table->string('scope_id', 80)->nullable();
            $table->jsonb('payload')->nullable();
            $table->ipAddress('ip')->nullable();
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carrier_audit');
        Schema::dropIfExists('carrier_inbox');
        Schema::dropIfExists('carrier_outbox');
    }
};

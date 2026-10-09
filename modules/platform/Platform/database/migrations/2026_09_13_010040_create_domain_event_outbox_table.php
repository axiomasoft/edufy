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
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.migrations.execute');
        // Замороженные имена §3.20; FK school_id/actor_id добавляет P2.2 (D235).
        Schema::create('domain_event_outbox', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 80);
            $table->smallInteger('schema_version')->default(1);
            $table->string('owner_module', 20);
            $table->uuid('school_id')->nullable()->index();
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
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE domain_event_outbox ADD CONSTRAINT domain_event_outbox_status_chk CHECK (status IN ('pending','delivering','delivered','dead'))");
        DB::statement("ALTER TABLE domain_event_outbox ADD CONSTRAINT domain_event_outbox_actor_type_chk CHECK (actor_type IN ('user','system','agent'))");
        DB::statement("ALTER TABLE domain_event_outbox ADD CONSTRAINT domain_event_outbox_actor_sync CHECK ((actor_type = 'system') = (actor_id IS NULL))");
        DB::statement("ALTER TABLE domain_event_outbox ADD CONSTRAINT domain_event_outbox_delivered_sync CHECK ((status = 'delivered') = (delivered_at IS NOT NULL))");
        DB::statement('ALTER TABLE domain_event_outbox ADD CONSTRAINT domain_event_outbox_version_chk CHECK (schema_version >= 1)');
        DB::statement('ALTER TABLE domain_event_outbox ADD CONSTRAINT domain_event_outbox_attempts_chk CHECK (attempts >= 0)');
        DB::statement("CREATE INDEX domain_event_outbox_due_idx ON domain_event_outbox (next_attempt_at, id) WHERE status = 'pending'");
        DB::statement("CREATE INDEX domain_event_outbox_dead_idx ON domain_event_outbox (created_at) WHERE status = 'dead' AND acknowledged_at IS NULL");
        DB::statement('CREATE INDEX domain_event_outbox_name_idx ON domain_event_outbox (name, created_at)');
        DB::statement("CREATE INDEX domain_event_outbox_stale_idx ON domain_event_outbox (claimed_at, id) WHERE status = 'delivering'");
    }

    public function down(): void
    {
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.migrations.execute');
        Schema::dropIfExists('domain_event_outbox');
    }
};

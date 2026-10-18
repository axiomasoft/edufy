<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Additive carrier columns for per-consumer delivery fencing. Old rows stay; nothing already applied is rewritten. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carrier_outbox', function (Blueprint $table): void {
            $table->string('aggregate_id')->nullable();
            $table->bigInteger('aggregate_revision')->nullable();
        });
        Schema::table('carrier_inbox', function (Blueprint $table): void {
            $table->string('disposition', 40)->nullable();
            $table->string('aggregate_id')->nullable();
            $table->bigInteger('aggregate_revision')->nullable();
        });
        Schema::create('carrier_intents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('event_id');
            $table->string('consumer_key', 80);
            $table->string('kind', 80);
            $table->string('state', 20);
            $table->string('idempotency_key', 120);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['event_id', 'consumer_key']);
        });
        DB::statement("ALTER TABLE carrier_intents ADD CONSTRAINT carrier_intents_state_chk CHECK (state IN ('pending','submitting','confirmed','failed','uncertain'))");
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            if (Schema::hasTable('carrier_intents')) {
                // Fence ingress before the empty check. The inbox comes first, as in the fenced consumer.
                DB::statement('LOCK TABLE carrier_inbox, carrier_intents, carrier_outbox IN ACCESS EXCLUSIVE MODE');
                if (DB::table('carrier_intents')->exists()) {
                    throw new LogicException('Schema rollback cannot discard durable carrier intents.');
                }
            }
            Schema::dropIfExists('carrier_intents');
            Schema::table('carrier_inbox', function (Blueprint $table): void {
                $table->dropColumn(['disposition', 'aggregate_id', 'aggregate_revision']);
            });
            Schema::table('carrier_outbox', function (Blueprint $table): void {
                $table->dropColumn(['aggregate_id', 'aggregate_revision']);
            });
        });
    }
};

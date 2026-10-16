<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiRunIntent;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * C4.2 U1: durable intent of a paid AI run, committed locally before any commerce call. operation_id is the
 * idempotency key of commerce.reservations.reserve (one per intent, never reused); consent_ref/data_ref record what
 * the run was admitted on. State is explicit and checked; the reservation id is the only commerce fact kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('operation_id')->unique('ai_run_intents_operation_key');
            $table->uuid('school_id')->index();
            $table->uuid('task_id')->nullable()->unique('ai_run_intents_task_key');
            $table->string('agent_code', 64);
            $table->string('account_ref', 255);
            $table->unsignedBigInteger('amount_minor');
            $table->string('consent_ref', 255)->nullable();
            $table->string('data_ref', 255)->nullable();
            $table->string('state', 20)->default('pending_reserve');
            $table->uuid('reservation_id')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
            $table->string('reason', 120)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampsTz();
            $table->index(['state', 'updated_at'], 'ai_run_intents_state_idx');
        });
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_run_intents_state_domain CHECK (state IN ('pending_reserve', 'reserve_unknown', 'reserved', 'rejected', 'released', 'captured'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_run_intents_amount_positive CHECK (amount_minor > 0)");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_run_intents_reserved_has_id CHECK (state NOT IN ('reserved', 'captured') OR reservation_id IS NOT NULL)");
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        if (Schema::hasTable($this->table())) {
            DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT custody_rollback_requires_empty CHECK (false)");
        }
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new AiRunIntent)->getTable();
    }
};

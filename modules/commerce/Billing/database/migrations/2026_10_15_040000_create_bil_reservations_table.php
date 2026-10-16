<?php

declare(strict_types=1);

use Billing\Domain\Models\Reservation;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * C4.1: durable credit reservations of caller operations. UNIQUE(caller, operation_id) makes reserve idempotent per
 * caller operation; request_hash detects a different body under the same id. States are explicit and checked.
 */
return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('caller', 40);
            $table->uuid('operation_id');
            $table->char('request_hash', 64);
            $table->string('account_ref', 255);
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->string('purpose', 255);
            $table->string('state', 10)->default('reserved');
            $table->timestampTz('lease_until');
            $table->timestampTz('settled_at')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestampsTz();
            $table->unique(['caller', 'operation_id'], 'bil_reservations_caller_operation_key');
            $table->index(['account_ref', 'state'], 'bil_reservations_account_state_idx');
        });
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT bil_reservations_state_domain CHECK (state IN ('reserved', 'captured', 'released', 'expired'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT bil_reservations_amount_positive CHECK (amount_minor > 0)");
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        if (Schema::hasTable($this->table())) {
            DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT custody_rollback_requires_empty CHECK (false)");
        }
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Reservation)->getTable();
    }
};

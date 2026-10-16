<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiRunIntent;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->boolean('reconcile_enabled')->default(true);
            $table->unsignedSmallInteger('reconcile_attempts')->default(0);
            $table->timestampTz('reconcile_after')->useCurrent();
            $table->uuid('reconcile_token')->nullable();
            $table->string('reconcile_error', 120)->nullable();
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        // A downgrade must not reset a used retry budget or erase a live claim.
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_intent_retry_rollback_safe CHECK (state NOT IN ('pending_reserve', 'reserve_unknown', 'reserved') AND reconcile_attempts = 0 AND reconcile_token IS NULL AND reconcile_enabled)");
        DB::statement("ALTER TABLE {$this->table()} DROP CONSTRAINT ai_intent_retry_rollback_safe");
        Schema::table($this->table(), fn (Blueprint $table) => $table->dropColumn(['reconcile_enabled', 'reconcile_attempts', 'reconcile_after', 'reconcile_token', 'reconcile_error']));
    }

    private function table(): string
    {
        return (new AiRunIntent)->getTable();
    }
};

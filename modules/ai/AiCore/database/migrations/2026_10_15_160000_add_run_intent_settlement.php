<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiRunExecution;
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
            $table->string('settlement_action', 10)->nullable();
            $table->uuid('settlement_operation_id')->nullable()->unique();
            $table->string('settlement_outcome', 10)->nullable();
        });
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_intent_settlement_action CHECK (settlement_action IN ('capture', 'release'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_intent_settlement_outcome CHECK (settlement_outcome IN ('pending', 'unknown', 'rejected', 'confirmed'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_intent_settlement_key CHECK ((settlement_action IS NULL AND settlement_operation_id IS NULL AND settlement_outcome IS NULL) OR (settlement_action IS NOT NULL AND settlement_operation_id IS NOT NULL AND settlement_outcome IS NOT NULL))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_intent_settlement_confirmed CHECK (settlement_outcome <> 'confirmed' OR (settlement_action = 'capture' AND state = 'captured') OR (settlement_action = 'release' AND state = 'released'))");
        $executions = (new AiRunExecution)->getTable();
        DB::statement("ALTER TABLE {$executions} DROP CONSTRAINT ai_run_executions_state_domain");
        DB::statement("ALTER TABLE {$executions} ADD CONSTRAINT ai_run_executions_state_domain CHECK (state IN ('queued', 'running', 'result_ready', 'uncertain', 'published', 'released'))");
        DB::statement("ALTER TABLE {$executions} DROP CONSTRAINT ai_run_executions_ready_has_result");
        DB::statement("ALTER TABLE {$executions} ADD CONSTRAINT ai_run_executions_ready_has_result CHECK (state NOT IN ('result_ready', 'published') OR result IS NOT NULL)");
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        // Refuse to erase operation keys that an installed worker may still need for reconciliation.
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_intent_rollback_safe CHECK (settlement_action IS NULL)");
        DB::statement("ALTER TABLE {$this->table()} DROP CONSTRAINT ai_intent_rollback_safe");
        $executions = (new AiRunExecution)->getTable();
        DB::statement("ALTER TABLE {$executions} DROP CONSTRAINT ai_run_executions_state_domain");
        DB::statement("ALTER TABLE {$executions} ADD CONSTRAINT ai_run_executions_state_domain CHECK (state IN ('queued', 'running', 'result_ready', 'uncertain'))");
        DB::statement("ALTER TABLE {$executions} DROP CONSTRAINT ai_run_executions_ready_has_result");
        DB::statement("ALTER TABLE {$executions} ADD CONSTRAINT ai_run_executions_ready_has_result CHECK (state <> 'result_ready' OR result IS NOT NULL)");
        DB::statement("ALTER TABLE {$this->table()} DROP CONSTRAINT ai_intent_settlement_key");
        DB::statement("ALTER TABLE {$this->table()} DROP CONSTRAINT ai_intent_settlement_confirmed");
        DB::statement("ALTER TABLE {$this->table()} DROP CONSTRAINT ai_intent_settlement_outcome");
        DB::statement("ALTER TABLE {$this->table()} DROP CONSTRAINT ai_intent_settlement_action");
        Schema::table($this->table(), fn (Blueprint $table) => $table->dropColumn(['settlement_action', 'settlement_operation_id', 'settlement_outcome']));
    }

    private function table(): string
    {
        return (new AiRunIntent)->getTable();
    }
};

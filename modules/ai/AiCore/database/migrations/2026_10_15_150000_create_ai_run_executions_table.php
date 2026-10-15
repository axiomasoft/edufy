<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiTask;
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
        $tasks = (new AiTask)->getTable();
        Schema::table($tasks, fn (Blueprint $table) => $table->uuid('reservation_id')->nullable());
        DB::statement("ALTER TABLE {$tasks} DROP CONSTRAINT ai_tasks_credit_account_xor");
        DB::statement("ALTER TABLE {$tasks} ADD CONSTRAINT ai_tasks_credit_account_xor CHECK (credits_cost = 0 OR credit_account_id IS NOT NULL OR reservation_id IS NOT NULL)");
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->uuid('task_id')->unique();
            $table->string('agent_code', 64);
            $table->text('prompt');
            $table->string('state', 20)->default('queued');
            $table->timestampTz('started_at')->nullable();
            $table->jsonb('result')->nullable();
            $table->string('reason', 120)->nullable();
            $table->timestampsTz();
            $table->index(['school_id', 'state', 'created_at']);
        });
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_run_executions_state_domain CHECK (state IN ('queued', 'running', 'result_ready', 'uncertain'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_run_executions_ready_has_result CHECK (state <> 'result_ready' OR result IS NOT NULL)");
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        $tasks = (new AiTask)->getTable();
        DB::statement("ALTER TABLE {$tasks} DROP CONSTRAINT ai_tasks_credit_account_xor");
        // Rollback refuses live reservation-backed tasks before discarding their reservation references.
        DB::statement("ALTER TABLE {$tasks} ADD CONSTRAINT ai_tasks_credit_account_xor CHECK (credits_cost = 0 OR credit_account_id IS NOT NULL)");
        Schema::table($tasks, fn (Blueprint $table) => $table->dropColumn('reservation_id'));
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new AiRunExecution)->getTable();
    }
};

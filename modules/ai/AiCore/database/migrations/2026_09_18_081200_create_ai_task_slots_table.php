<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiTaskSlot;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('task_id')->primary();
            $table->string('agent_code', 50);
            $table->string('subject_type', 255)->nullable();
            $table->uuid('subject_id')->nullable();
            $table->uuid('credit_account_id')->nullable();
            $table->foreignUuid('initiated_by')->nullable()->constrained(table: 'users')->nullOnDelete();
            $table->decimal('estimate', total: 12, places: 4);
            $table->timestampTz('started_at');
            $table->string('contour', 12)->nullable();
            $table->timestampTz('reservation_escalated_at')->nullable();
            $table->index('credit_account_id', 'ai_task_slots_credit_account_idx');
            $table->index('started_at', 'ai_task_slots_started_at_idx');
        });

        DB::statement(
            'CREATE UNIQUE INDEX ai_task_slots_active_subject_uniq ON '.$this->table()
            .' (agent_code, subject_type, subject_id) WHERE subject_id IS NOT NULL',
        );
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new AiTaskSlot)->getTable();
    }
};

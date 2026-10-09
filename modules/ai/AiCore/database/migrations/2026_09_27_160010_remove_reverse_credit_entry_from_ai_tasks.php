<?php

declare(strict_types=1);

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
        // A3.1: installations created before A3.1 may still carry the former cross-service FK.
        DB::statement('ALTER TABLE '.(new AiTask)->getTable().' DROP CONSTRAINT IF EXISTS ai_tasks_credit_entry_id_foreign');
        Schema::table((new AiTask)->getTable(), function (Blueprint $table): void {
            $table->dropColumn('credit_entry_id');
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        $tasks = (new AiTask)->getTable();
        // A3.1 (ADR-006): rollback restores only the column (commerce owner ID, no cross-service FK). Re-deriving the
        // consume entry per task needs the commerce ledger contract (pending:C4.2); left NULL on rollback.
        Schema::table($tasks, function (Blueprint $table): void {
            $table->uuid('credit_entry_id')->nullable();
        });
    }
};

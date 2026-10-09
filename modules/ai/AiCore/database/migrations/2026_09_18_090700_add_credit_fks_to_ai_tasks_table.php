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
        $tasks = (new AiTask)->getTable();
        $accounts = 'bil_credit_accounts';
        $entries = 'bil_credit_entries';

        if (! Schema::hasColumn($tasks, 'credit_entry_id')) {
            Schema::table($tasks, function (Blueprint $table): void {
                $table->uuid('credit_entry_id')->nullable()->after('credit_account_id');
            });
        }

        // A3.1 (ADR-006): credit_account_id / credit_entry_id are commerce owner IDs; no cross-service FK to
        // commerce.{$accounts} / commerce.{$entries}. Existence is checked by the commerce contract (pending:B/C).
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        $tasks = (new AiTask)->getTable();

        DB::statement('ALTER TABLE ai_tasks DROP CONSTRAINT IF EXISTS ai_tasks_credit_entry_id_foreign');
        DB::statement('ALTER TABLE ai_tasks DROP CONSTRAINT IF EXISTS ai_tasks_credit_account_id_foreign');

        if (Schema::hasColumn($tasks, 'credit_entry_id')) {
            Schema::table($tasks, function (Blueprint $table): void {
                $table->dropColumn('credit_entry_id');
            });
        }
    }
};

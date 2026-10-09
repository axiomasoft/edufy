<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiTask;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        $tasks = (new AiTask)->getTable();
        $accounts = (new CreditAccount)->getTable();
        $entries = (new CreditEntry)->getTable();

        if (! Schema::hasColumn($tasks, 'credit_entry_id')) {
            Schema::table($tasks, function (Blueprint $table): void {
                $table->uuid('credit_entry_id')->nullable()->after('credit_account_id');
            });
        }

        DB::statement("ALTER TABLE {$tasks} ADD CONSTRAINT ai_tasks_credit_account_id_foreign FOREIGN KEY (credit_account_id) REFERENCES {$accounts} (id) ON DELETE RESTRICT");
        DB::statement("ALTER TABLE {$tasks} ADD CONSTRAINT ai_tasks_credit_entry_id_foreign FOREIGN KEY (credit_entry_id) REFERENCES {$entries} (id) ON DELETE RESTRICT");
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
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

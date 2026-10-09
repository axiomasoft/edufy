<?php

declare(strict_types=1);

use AiCore\Application\Ports\Platform\DataLifecycleRegistry;
use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use AiCore\Domain\Models\AiTask;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::table((new AiTask)->getTable(), function (Blueprint $table): void {
            $table->dropForeign(['credit_entry_id']);
            $table->dropColumn('credit_entry_id');
        });
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        $tasks = (new AiTask)->getTable();
        $entries = 'bil_credit_entries';
        Schema::table($tasks, function (Blueprint $table) use ($entries): void {
            $table->foreignUuid('credit_entry_id')->nullable()->constrained(table: $entries)->restrictOnDelete();
        });
        app(DataLifecycleRegistry::class)->forEachContext(operation: function (): void {
            $ledger = app(CreditLedgerQuery::class);
            foreach (AiTask::query()->lazyById() as $task) {
                $entryId = $ledger->consumeEntryId(referenceType: $task->getMorphClass(), referenceId: $task->id);
                if ($entryId !== null) {
                    AiTask::query()->whereKey($task->id)->update(['credit_entry_id' => $entryId]);
                }
            }
        });
    }
};

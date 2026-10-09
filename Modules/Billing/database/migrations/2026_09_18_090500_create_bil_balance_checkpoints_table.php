<?php

declare(strict_types=1);

use Billing\Domain\Models\BalanceCheckpoint;
use Billing\Domain\Models\CreditAccount;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained(table: (new CreditAccount)->getTable())->restrictOnDelete();
            $table->timestampTz('as_of');
            $table->decimal('snapshot_balance', total: 14, places: 4);
            $table->unsignedBigInteger('last_seq');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['account_id', 'last_seq'], 'bil_balance_checkpoints_account_seq_uniq');
            $table->index(['account_id', 'as_of'], 'bil_balance_checkpoints_account_as_of_idx');
        });
    }

    public function down(): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new BalanceCheckpoint)->getTable();
    }
};

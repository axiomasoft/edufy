<?php

declare(strict_types=1);

use Billing\Application\Ledger\BackfillLedgerSeq;
use Billing\Domain\Models\BalanceCheckpoint;
use Billing\Domain\Models\CreditEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::table($this->entries(), function (Blueprint $table): void {
            $table->unsignedBigInteger('seq')->nullable();
        });

        (new BackfillLedgerSeq)->apply();

        $remaining = DB::table($this->entries())->whereNull('seq')->count();
        if ($remaining > 0) {
            throw new LogicException("Ledger seq backfill left {$remaining} NULL seq rows.");
        }

        DB::statement("ALTER TABLE {$this->entries()} ALTER COLUMN seq SET NOT NULL");

        DB::statement("CREATE UNIQUE INDEX bil_credit_entries_account_seq_uniq ON {$this->entries()} (account_id, seq)");

        Schema::table($this->checkpoints(), function (Blueprint $table): void {
            $table->uuid('last_entry_id')->nullable();
        });

        DB::statement(<<<SQL
            UPDATE {$this->checkpoints()} AS checkpoint
            SET last_entry_id = entry.id
            FROM {$this->entries()} AS entry
            WHERE entry.account_id = checkpoint.account_id
              AND entry.seq = checkpoint.last_seq
            SQL);

        DB::statement("ALTER TABLE {$this->checkpoints()} ADD CONSTRAINT bil_balance_checkpoints_last_entry_id_foreign FOREIGN KEY (last_entry_id) REFERENCES {$this->entries()} (id) ON DELETE RESTRICT");
    }

    public function down(): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        DB::statement("ALTER TABLE {$this->checkpoints()} DROP CONSTRAINT IF EXISTS bil_balance_checkpoints_last_entry_id_foreign");

        Schema::table($this->checkpoints(), function (Blueprint $table): void {
            $table->dropColumn('last_entry_id');
        });

        DB::statement('DROP INDEX IF EXISTS bil_credit_entries_account_seq_uniq');

        Schema::table($this->entries(), function (Blueprint $table): void {
            $table->dropColumn('seq');
        });
    }

    private function entries(): string
    {
        return (new CreditEntry)->getTable();
    }

    private function checkpoints(): string
    {
        return (new BalanceCheckpoint)->getTable();
    }
};

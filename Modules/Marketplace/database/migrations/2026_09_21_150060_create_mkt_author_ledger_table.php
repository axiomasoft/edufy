<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktPurchase;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('author_profile_id')->constrained(table: (new MktAuthorProfile)->getTable())->restrictOnDelete();
            $table->char('currency', 3);
            $table->uuid('prev_entry_id')->nullable();
            $table->decimal('delta', total: 14, places: 2);
            $table->decimal('balance_after', total: 14, places: 2);
            $table->string('entry_type', 15);
            $table->foreignUuid('purchase_id')->nullable()->constrained(table: (new MktPurchase)->getTable())->restrictOnDelete();
            $table->string('payout_reference_key', 100)->nullable();
            $table->jsonb('payout_reference')->nullable();
            $table->string('comment')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['author_profile_id', 'id'], 'mkt_author_ledger_author_id_idx');
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_author_ledger_prev_entry_id_foreign FOREIGN KEY (prev_entry_id) REFERENCES {$this->table()} (id) ON DELETE RESTRICT");

        $entryTypes = $this->enumValues(MktLedgerEntryType::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_author_ledger_entry_type_domain CHECK (entry_type IN ({$entryTypes}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_author_ledger_currency_rub CHECK (currency = 'RUB')");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_author_ledger_payout_key_sync CHECK ((entry_type = 'payout') = (payout_reference_key IS NOT NULL))");
        DB::statement("CREATE UNIQUE INDEX mkt_author_ledger_chain_uniq ON {$this->table()} (author_profile_id, currency, prev_entry_id) NULLS NOT DISTINCT");
        DB::statement("CREATE UNIQUE INDEX mkt_author_ledger_sale_income_uniq ON {$this->table()} (purchase_id) WHERE entry_type = 'sale_income'");
        DB::statement("CREATE UNIQUE INDEX mkt_author_ledger_refund_reversal_uniq ON {$this->table()} (purchase_id) WHERE entry_type = 'refund_reversal'");
        DB::statement("CREATE UNIQUE INDEX mkt_author_ledger_payout_ref_uniq ON {$this->table()} (author_profile_id, payout_reference_key) WHERE entry_type = 'payout'");
    }

    public function down(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new MktAuthorLedgerEntry)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};

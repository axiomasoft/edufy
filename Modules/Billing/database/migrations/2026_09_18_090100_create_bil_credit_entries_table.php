<?php

declare(strict_types=1);

use Billing\Contracts\CreditEntryType;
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
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained(table: (new CreditAccount)->getTable())->restrictOnDelete();
            $table->uuid('prev_entry_id')->nullable();
            $table->decimal('delta', total: 14, places: 4);
            $table->decimal('balance_after', total: 14, places: 4);
            $table->string('entry_type', 15);
            $table->nullableUuidMorphs('reference');
            $table->unsignedBigInteger('subscription_id')->nullable();
            $table->string('period_key', 40)->nullable();
            $table->text('comment')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['account_id', 'created_at'], 'bil_credit_entries_account_created_idx');
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT bil_credit_entries_prev_entry_id_foreign FOREIGN KEY (prev_entry_id) REFERENCES {$this->table()} (id) ON DELETE RESTRICT");

        $entryTypes = $this->enumValues(CreditEntryType::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT bil_credit_entries_entry_type_domain CHECK (entry_type IN ({$entryTypes}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT bil_credit_entries_delta_nonzero CHECK (delta <> 0)");
        DB::statement("CREATE UNIQUE INDEX bil_credit_entries_chain_uniq ON {$this->table()} (account_id, prev_entry_id) NULLS NOT DISTINCT");
        DB::statement("CREATE UNIQUE INDEX bil_credit_entries_consume_reference_uniq ON {$this->table()} (reference_type, reference_id) WHERE entry_type = 'consume'");
        DB::statement("CREATE UNIQUE INDEX bil_credit_entries_plan_grant_period_uniq ON {$this->table()} (account_id, entry_type, period_key) WHERE entry_type = 'plan_grant'");
    }

    public function down(): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new CreditEntry)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};

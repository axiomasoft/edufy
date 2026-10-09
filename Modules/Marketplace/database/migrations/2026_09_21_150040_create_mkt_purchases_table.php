<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktPurchase;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('listing_id')->constrained(table: (new MktListing)->getTable())->restrictOnDelete();
            $table->foreignUuid('buyer_id')->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('student_id')->constrained(table: 'users')->restrictOnDelete();
            $table->uuid('payment_id')->nullable()->index('mkt_purchases_payment_id_idx');
            $table->decimal('amount', total: 14, places: 2);
            $table->char('currency', 3)->default('RUB');
            $table->decimal('commission_rate', total: 6, places: 4);
            $table->decimal('commission_amount', total: 14, places: 2);
            $table->decimal('author_amount', total: 14, places: 2);
            $table->string('sale_channel', 20)->nullable();
            $table->string('status', 15)->default(MktPurchaseStatus::Pending->value);
            $table->timestampTz('paid_at')->nullable();
            $table->timestampsTz();
            $table->index('buyer_id', 'mkt_purchases_buyer_idx');
            $table->index('student_id', 'mkt_purchases_student_idx');
            $table->index(['listing_id', 'paid_at'], 'mkt_purchases_listing_paid_idx');
        });

        $statuses = $this->enumValues(MktPurchaseStatus::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_purchases_status_domain CHECK (status IN ({$statuses}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_purchases_currency_rub CHECK (currency = 'RUB')");
        DB::statement("CREATE UNIQUE INDEX mkt_purchases_payment_id_uniq ON {$this->table()} (payment_id) WHERE payment_id IS NOT NULL");
        DB::statement("CREATE UNIQUE INDEX mkt_purchases_active_listing_student_uniq ON {$this->table()} (listing_id, student_id) WHERE status IN ('pending','paid')");
    }

    public function down(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new MktPurchase)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};

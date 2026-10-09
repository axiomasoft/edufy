<?php

declare(strict_types=1);

use Billing\Domain\Enums\PaymentProvider;
use Billing\Domain\Enums\PaymentStatus;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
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
            $table->foreignUuid('invoice_id')->nullable()->constrained(table: (new Invoice)->getTable())->nullOnDelete();
            $table->uuidMorphs('customer');
            $table->string('provider', 30);
            $table->string('external_id', 120)->nullable();
            $table->decimal('amount', total: 14, places: 2);
            $table->char('currency', 3)->default('RUB');
            $table->string('status', 10)->default(PaymentStatus::Pending->value);
            $table->jsonb('fiscal_receipt')->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->timestampsTz();
            $table->index(['customer_type', 'customer_id'], 'bil_payments_customer_idx');
        });

        $providers = $this->enumValues(PaymentProvider::cases());
        $statuses = $this->enumValues(PaymentStatus::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT bil_payments_provider_domain CHECK (provider IN ({$providers}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT bil_payments_status_domain CHECK (status IN ({$statuses}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT bil_payments_currency_rub CHECK (currency = 'RUB')");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT bil_payments_external_id_provider CHECK (external_id IS NOT NULL OR provider IN ('bank_transfer', 'manual'))");
        DB::statement("CREATE UNIQUE INDEX bil_payments_provider_external_uniq ON {$this->table()} (provider, external_id) WHERE external_id IS NOT NULL");
    }

    public function down(): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Payment)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};

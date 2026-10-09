<?php

declare(strict_types=1);

use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Models\Invoice;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        DB::statement('CREATE SEQUENCE IF NOT EXISTS bil_invoice_number_seq START WITH 1 INCREMENT BY 1');

        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuidMorphs('customer');
            $table->string('number', 30)->unique();
            $table->string('status', 10)->default(InvoiceStatus::Draft->value);
            $table->char('currency', 3)->default('RUB');
            $table->decimal('amount', total: 14, places: 2);
            $table->jsonb('items');
            $table->date('due_at')->nullable();
            $table->timestampTz('issued_at')->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->timestampsTz();
            $table->index(['customer_type', 'customer_id'], 'bil_invoices_customer_idx');
            $table->index(['status', 'due_at'], 'bil_invoices_status_due_idx');
        });

        $statuses = $this->enumValues(InvoiceStatus::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT bil_invoices_status_domain CHECK (status IN ({$statuses}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT bil_invoices_currency_rub CHECK (currency = 'RUB')");
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION bil_generate_invoice_number()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF NEW.number IS NULL OR NEW.number = '' THEN
                    NEW.number := to_char(CURRENT_DATE, 'YYYY') || '-' || lpad(nextval('bil_invoice_number_seq')::text, 6, '0');
                END IF;

                RETURN NEW;
            END;
            $$;
            SQL);
        DB::statement("CREATE TRIGGER bil_invoices_number_trg BEFORE INSERT ON {$this->table()} FOR EACH ROW EXECUTE FUNCTION bil_generate_invoice_number()");
    }

    public function down(): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        DB::statement("DROP TRIGGER IF EXISTS bil_invoices_number_trg ON {$this->table()}");
        DB::statement('DROP FUNCTION IF EXISTS bil_generate_invoice_number()');
        Schema::dropIfExists($this->table());
        DB::statement('DROP SEQUENCE IF EXISTS bil_invoice_number_seq');
    }

    private function table(): string
    {
        return (new Invoice)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};

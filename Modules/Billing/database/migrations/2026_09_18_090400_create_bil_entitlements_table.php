<?php

declare(strict_types=1);

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Entitlement;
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
            $table->string('feature_code', 40);
            $table->boolean('enabled')->default(true);
            $table->decimal('value', total: 14, places: 4)->nullable();
            $table->string('reset_interval', 10)->nullable();
            $table->timestampsTz();
            $table->unique(['account_id', 'feature_code'], 'bil_entitlements_account_feature_uniq');
        });
    }

    public function down(): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Entitlement)->getTable();
    }
};

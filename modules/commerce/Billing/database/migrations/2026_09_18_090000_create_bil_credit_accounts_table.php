<?php

declare(strict_types=1);

use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuidMorphs('holder');
            $table->decimal('balance', total: 14, places: 4)->default(0);
            $table->decimal('low_balance_threshold', total: 14, places: 4)->nullable();
            $table->jsonb('auto_topup')->nullable();
            $table->timestampsTz();
            $table->unique(['holder_type', 'holder_id'], 'bil_credit_accounts_holder_uniq');
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new CreditAccount)->getTable();
    }
};

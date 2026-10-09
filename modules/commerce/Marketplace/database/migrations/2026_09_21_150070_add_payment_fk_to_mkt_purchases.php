<?php

declare(strict_types=1);

use Billing\Domain\Models\Payment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Models\MktPurchase;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->foreign('payment_id')
                ->references('id')
                ->on((new Payment)->getTable())
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropForeign(['payment_id']);
        });
    }

    private function table(): string
    {
        return (new MktPurchase)->getTable();
    }
};

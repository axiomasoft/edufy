<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Models\MktListing;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->boolean('operator_not_executor')->default(false)->after('age_to');
        });
    }

    public function down(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropColumn('operator_not_executor');
        });
    }

    private function table(): string
    {
        return (new MktListing)->getTable();
    }
};

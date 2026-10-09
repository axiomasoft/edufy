<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->boolean('operator_not_executor')->default(false)->after('age_to');
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropColumn('operator_not_executor');
        });
    }

    private function table(): string
    {
        return (new MktListing)->getTable();
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Enums\MktAuthorTaxStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->string('tax_status', 20)->nullable()->after('payout_details');
            $table->timestampTz('tax_status_verified_at')->nullable()->after('tax_status');
        });

        $statuses = implode(',', array_map(static fn (MktAuthorTaxStatus $case): string => "'{$case->value}'", MktAuthorTaxStatus::cases()));
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_author_profiles_tax_status_domain CHECK (tax_status IS NULL OR tax_status IN ({$statuses}))");
    }

    public function down(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropColumn(['tax_status', 'tax_status_verified_at']);
        });
    }

    private function table(): string
    {
        return (new MktAuthorProfile)->getTable();
    }
};

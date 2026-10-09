<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Models\MktCommissionScheduleEntry;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->decimal('commission_rate', total: 6, places: 4);
            $table->timestampTz('announced_at');
            $table->timestampTz('effective_at');
            $table->timestampTz('created_at')->useCurrent();
            $table->index('effective_at', 'mkt_commission_schedule_effective_idx');
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_commission_schedule_announced_before_effective CHECK (announced_at <= effective_at)");
    }

    public function down(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new MktCommissionScheduleEntry)->getTable();
    }
};

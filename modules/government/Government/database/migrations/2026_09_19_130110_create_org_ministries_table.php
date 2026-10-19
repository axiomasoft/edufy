<?php

declare(strict_types=1);

use Government\Domain\Models\Ministry;
use Government\Domain\Models\Region;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create((new Ministry)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->foreignUuid('region_id')->nullable()->index()->constrained(table: (new Region)->getTable())->nullOnDelete();
            $table->string('code', 50)->nullable()->unique();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((new Ministry)->getTable());
    }
};

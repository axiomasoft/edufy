<?php

declare(strict_types=1);

use Government\Domain\Models\Country;
use Government\Domain\Models\Region;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $regions = (new Region)->getTable();
        $countries = (new Country)->getTable();

        Schema::create($countries, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 2)->unique();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });
        Schema::create($regions, function (Blueprint $table) use ($countries): void {
            $table->uuid('id')->primary();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->string('country', 50)->nullable(); // Compatibility display field, never used for ancestry.
            $table->foreignUuid('country_id')->constrained(table: $countries)->restrictOnDelete();
            $table->uuid('ministry_id')->nullable(); // Ministry FK belongs to P13.1.
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->unique(['id', 'country_id']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('org_ministries')) {
            DB::statement('ALTER TABLE org_ministries DROP CONSTRAINT IF EXISTS org_ministries_region_id_foreign');
        }
        Schema::dropIfExists((new Region)->getTable());
        Schema::dropIfExists((new Country)->getTable());
    }
};

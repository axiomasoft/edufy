<?php

declare(strict_types=1);

use Government\Domain\Models\Country;
use Government\Domain\Models\Region;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new School)->getTable(), function (Blueprint $table): void {
            $table->foreignUuid('country_id')->nullable()->index()->constrained(table: (new Country)->getTable())->restrictOnDelete();
            $table->uuid('region_id')->nullable()->index();
            $table->foreign(['region_id', 'country_id'])->references(['id', 'country_id'])->on((new Region)->getTable())->restrictOnDelete();
        });
        DB::statement('ALTER TABLE org_schools ADD CONSTRAINT org_school_territory CHECK (region_id IS NULL OR country_id IS NOT NULL)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE org_schools DROP CONSTRAINT org_school_territory');
        Schema::table((new School)->getTable(), function (Blueprint $table): void {
            $table->dropForeign(['region_id', 'country_id']);
            $table->dropForeign(['country_id']);
            $table->dropColumn(['region_id', 'country_id']);
        });
    }
};

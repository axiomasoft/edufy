<?php

declare(strict_types=1);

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
            $table->foreignUuid('country_id')->nullable()->index();
            $table->uuid('region_id')->nullable()->index();
            // A3.1: no cross-service FK to government.org_regions (owner ID only, ADR-006)
        });
        DB::statement('ALTER TABLE org_schools ADD CONSTRAINT org_school_territory CHECK (region_id IS NULL OR country_id IS NOT NULL)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE org_schools DROP CONSTRAINT org_school_territory');
        Schema::table((new School)->getTable(), function (Blueprint $table): void {
            $table->dropColumn(['region_id', 'country_id']);
        });
    }
};

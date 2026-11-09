<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Moderation\Domain\Models\ReportableType;
use Moderation\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('moderation.migrations.execute');
        // The former probe of learning's crs_courses was removed (ported from mirror main 9dc18af4): under ADR-006 the
        // moderation migrator sees only the moderation schema, so it could never fire; the crs_courses.scope delta
        // belongs to the learning owner (P0.15).

        if (Schema::hasTable((new ReportableType)->getTable())) {
            $table = (new ReportableType)->getTable();
            $exists = DB::table($table)->where('type', 'mkt_listings')->exists();
            if (! $exists) {
                $now = now('UTC');
                DB::table($table)->insert([
                    'id' => (string) Str::uuid7(),
                    'type' => 'mkt_listings',
                    'owner_module' => 'marketplace',
                    'carrier' => 'local_id',
                    'target_table' => 'mkt_listings',
                    'prescreen_policy' => null,
                    'is_active' => true,
                    'description' => 'Marketplace listing report target',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        OwnerAdmission::require('moderation.migrations.execute');
        if (Schema::hasTable((new ReportableType)->getTable())) {
            DB::table((new ReportableType)->getTable())->where('type', 'mkt_listings')->delete();
        }
    }
};

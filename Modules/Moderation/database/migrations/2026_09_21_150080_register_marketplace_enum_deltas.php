<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Moderation\Domain\Models\ReportableType;

return new class extends Migration
{
    public function up(): void
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.migrations.execute');
        if (Schema::hasTable('crs_courses')) {
            throw new LogicException('crs_courses exists: apply crs_courses.scope author_marketplace delta in the owning crs_ wave (P0.15), not here.');
        }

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
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.migrations.execute');
        if (Schema::hasTable((new ReportableType)->getTable())) {
            DB::table((new ReportableType)->getTable())->where('type', 'mkt_listings')->delete();
        }
    }
};

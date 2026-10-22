<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * S4/S5 (settings-invariants): `stale_revision` is the highest snapshot_changed revision that touched the row's keys
 * (stale while it exceeds `version`); `strict_keys` are covered keys the Platform catalog declares freshness=strict.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE carrier_policy_snapshot ADD COLUMN stale_revision bigint NULL');
        DB::statement("ALTER TABLE carrier_policy_snapshot ADD COLUMN strict_keys jsonb NOT NULL DEFAULT '[]'::jsonb");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE carrier_policy_snapshot DROP COLUMN strict_keys');
        DB::statement('ALTER TABLE carrier_policy_snapshot DROP COLUMN stale_revision');
    }
};

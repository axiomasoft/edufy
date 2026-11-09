<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** S1 (settings-invariants): a snapshot row records the keyset it covers; existing rows cover exactly their value keys. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE carrier_policy_snapshot ADD COLUMN keys jsonb NOT NULL DEFAULT '[]'::jsonb");
        DB::statement("UPDATE carrier_policy_snapshot SET keys = COALESCE((SELECT jsonb_agg(k ORDER BY k) FROM jsonb_object_keys(\"values\") AS k), '[]'::jsonb)");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE carrier_policy_snapshot DROP COLUMN keys');
    }
};

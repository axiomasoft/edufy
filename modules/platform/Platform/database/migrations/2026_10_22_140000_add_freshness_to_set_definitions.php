<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * S5 (settings-invariants): a definition declared freshness=strict is never served stale by a consumer inside a
 * transaction (CapabilityUnavailable instead of the last known value). Default eventual keeps current behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE set_definitions ADD COLUMN freshness varchar(16) NOT NULL DEFAULT 'eventual' CHECK (freshness IN ('strict', 'eventual'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE set_definitions DROP COLUMN freshness');
    }
};

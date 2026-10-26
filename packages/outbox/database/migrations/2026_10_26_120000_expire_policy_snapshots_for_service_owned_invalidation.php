<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // v1 could not reach foreign services. Require a refresh after the v2 recipient cutover, retaining all
        // last-known values, floors, strict-key metadata and versions for the existing outage/transaction rules.
        DB::table('carrier_policy_snapshot')->update([
            'fresh_until' => DB::raw("LEAST(fresh_until, TIMESTAMPTZ '1970-01-01 00:00:00+00')"),
        ]);
    }

    public function down(): void
    {
        // Expired cache data cannot safely be declared fresh again on rollback.
    }
};

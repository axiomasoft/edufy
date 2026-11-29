<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array FUNCTIONS = [
        'government.gov_jurisdiction_authority_begin()',
        'government.gov_jurisdiction_authority_capture()',
    ];

    public function up(): void
    {
        foreach (self::FUNCTIONS as $signature) {
            DB::statement("ALTER FUNCTION {$signature} SET search_path = pg_catalog, pg_temp");
        }
    }

    public function down(): void
    {
        foreach (self::FUNCTIONS as $signature) {
            DB::statement("ALTER FUNCTION {$signature} SET search_path = pg_catalog");
        }
    }
};

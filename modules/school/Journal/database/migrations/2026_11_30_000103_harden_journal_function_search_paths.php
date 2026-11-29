<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array FUNCTIONS = [
        'school.jrn_reporting_capture_begin()',
        'school.jrn_reporting_capture_row()',
        'school.jrn_gia_capture_begin()',
        'school.jrn_gia_capture_row()',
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

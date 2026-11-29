<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array FUNCTIONS = [
        'school.idt_enrollment_capture_begin()',
        'school.idt_enrollment_capture_row()',
        'school.idt_staff_capture_begin()',
        'school.idt_staff_capture_row()',
        'school.idt_document_capture_begin()',
        'school.idt_document_capture_row()',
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

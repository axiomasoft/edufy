<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sensitive-read audit: carrier_audit.created_at was created with the framework default time precision 0, so a sensitive read audited at
 * 12:00:00.123456 was stored rounded and its historical evidence (payload read_at == created_at) could no longer be
 * verified. Widening to microseconds is lossless for existing rows; nothing already applied is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE carrier_audit ALTER COLUMN created_at TYPE timestamp(6) with time zone');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE carrier_audit ALTER COLUMN created_at TYPE timestamp(0) with time zone');
    }
};

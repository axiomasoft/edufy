<?php

declare(strict_types=1);

use Files\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('files.migrations.execute');
        // A legacy open-ended hold may have originated from a finite request.
        DB::statement("ALTER TABLE files.att_legal_holds ADD COLUMN IF NOT EXISTS requested_until timestamptz DEFAULT '-infinity'");
        DB::statement('ALTER TABLE files.att_legal_holds ALTER COLUMN requested_until DROP DEFAULT');
    }

    public function down(): void
    {
        // Preserve the original deadlines across application rollback.
    }
};

<?php

declare(strict_types=1);

use ContentStudio\Domain\Knowledge\Models\KbEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        DB::statement('ALTER TABLE '.(new KbEntry)->getTable().' DROP CONSTRAINT IF EXISTS kb_entries_scope_sync');
        DB::statement('ALTER TABLE '.(new KbEntry)->getTable()." ADD CONSTRAINT kb_entries_scope_sync CHECK (
            (scope_type IS NULL AND scope_id IS NULL)
            OR (scope_type IN ('org_regions', 'org_schools', 'org_classes', 'org_school_networks') AND scope_id IS NOT NULL)
        )");
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        DB::statement('ALTER TABLE '.(new KbEntry)->getTable().' DROP CONSTRAINT IF EXISTS kb_entries_scope_sync');
        DB::statement('ALTER TABLE '.(new KbEntry)->getTable()." ADD CONSTRAINT kb_entries_scope_sync CHECK (
            (scope_type IS NULL AND scope_id IS NULL)
            OR (scope_type IN ('org_schools', 'org_classes') AND scope_id IS NOT NULL)
        )");
    }
};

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
        DB::statement('ALTER TABLE '.(new KbEntry)->getTable()." ADD CONSTRAINT kb_entries_published_moderation_check CHECK (
            status <> 'published' OR (moderated_by IS NOT NULL AND moderated_at IS NOT NULL)
        )");
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        DB::statement('ALTER TABLE '.(new KbEntry)->getTable().' DROP CONSTRAINT IF EXISTS kb_entries_published_moderation_check');
    }
};

<?php

declare(strict_types=1);

use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');

        // Only a signed, complete page can establish command coverage. Existing event offsets cannot.
        DB::statement('ALTER TABLE commerce.bil_projection_cursors
            ADD COLUMN complete_through_journal_seq BIGINT NOT NULL DEFAULT 0 CHECK (complete_through_journal_seq >= 0)');
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');

        DB::statement('ALTER TABLE commerce.bil_projection_cursors DROP COLUMN complete_through_journal_seq');
    }
};

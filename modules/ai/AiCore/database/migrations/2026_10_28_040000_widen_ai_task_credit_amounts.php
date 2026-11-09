<?php

declare(strict_types=1);

use AiCore\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        // A signed bigint of minor units needs 15 integral credit digits and four fractional digits.
        DB::statement('ALTER TABLE ai_tasks ALTER COLUMN estimate TYPE numeric(19,4), ALTER COLUMN credits_cost TYPE numeric(19,4)');
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        // PostgreSQL rejects overflow atomically: neither column narrows if a stored amount cannot fit.
        DB::statement('ALTER TABLE ai_tasks ALTER COLUMN estimate TYPE numeric(12,4), ALTER COLUMN credits_cost TYPE numeric(12,4)');
    }
};

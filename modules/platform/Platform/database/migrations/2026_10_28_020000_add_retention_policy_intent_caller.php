<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Platform\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        // NULL preserves legacy owner-only custody. The existing custody trigger makes this column immutable.
        DB::statement('ALTER TABLE retention_policy_intents ADD COLUMN caller_service varchar(64) NULL');
        DB::statement("ALTER TABLE retention_policy_intents ADD CONSTRAINT retention_policy_intent_caller_shape
            CHECK (caller_service IS NULL OR (caller_service ~ '^[a-z][a-z0-9_]{0,63}$' AND caller_service <> 'platform'))");
    }

    public function down(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        // Erasing caller custody would turn remote operations into legacy owner-only records.
        DB::statement('ALTER TABLE retention_policy_intents ADD CONSTRAINT retention_intent_caller_requires_empty CHECK (false)');
        DB::statement('ALTER TABLE retention_policy_intents DROP CONSTRAINT retention_intent_caller_requires_empty');
        DB::statement('ALTER TABLE retention_policy_intents DROP COLUMN caller_service');
    }
};

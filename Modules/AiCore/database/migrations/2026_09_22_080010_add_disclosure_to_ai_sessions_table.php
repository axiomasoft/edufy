<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        DB::statement("ALTER TABLE ai_sessions ADD COLUMN disclosure_shown_at jsonb NOT NULL DEFAULT '[]'::jsonb");
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        DB::statement('ALTER TABLE ai_sessions DROP COLUMN IF EXISTS disclosure_shown_at');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * ADR-006: ai_task_id in jrn_marks / jrn_submissions / jrn_behavior_notes is an ai owner ID; the former
     * FKs to ai.ai_tasks (ON DELETE SET NULL) are cross-service and are not created. Kept as a no-op so existing
     * installations keep a consistent migrations table; the SET NULL effect becomes an ai event (owning protocol pending).
     */
    public function up(): void {}

    public function down(): void
    {
        DB::statement('ALTER TABLE jrn_marks DROP CONSTRAINT IF EXISTS jrn_marks_ai_task_id_foreign');
        DB::statement('ALTER TABLE jrn_submissions DROP CONSTRAINT IF EXISTS jrn_submissions_ai_task_id_foreign');
        DB::statement('ALTER TABLE jrn_behavior_notes DROP CONSTRAINT IF EXISTS jrn_behavior_notes_ai_task_id_foreign');
    }
};

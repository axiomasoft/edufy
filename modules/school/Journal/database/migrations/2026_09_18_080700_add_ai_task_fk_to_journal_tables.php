<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $tasks = 'ai_tasks';

        DB::statement("ALTER TABLE jrn_marks ADD CONSTRAINT jrn_marks_ai_task_id_foreign FOREIGN KEY (ai_task_id) REFERENCES {$tasks} (id) ON DELETE SET NULL");
        DB::statement("ALTER TABLE jrn_submissions ADD CONSTRAINT jrn_submissions_ai_task_id_foreign FOREIGN KEY (ai_task_id) REFERENCES {$tasks} (id) ON DELETE SET NULL");
        DB::statement("ALTER TABLE jrn_behavior_notes ADD CONSTRAINT jrn_behavior_notes_ai_task_id_foreign FOREIGN KEY (ai_task_id) REFERENCES {$tasks} (id) ON DELETE SET NULL");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE jrn_marks DROP CONSTRAINT IF EXISTS jrn_marks_ai_task_id_foreign');
        DB::statement('ALTER TABLE jrn_submissions DROP CONSTRAINT IF EXISTS jrn_submissions_ai_task_id_foreign');
        DB::statement('ALTER TABLE jrn_behavior_notes DROP CONSTRAINT IF EXISTS jrn_behavior_notes_ai_task_id_foreign');
    }
};

<?php

declare(strict_types=1);

use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('agent_id')->constrained(table: (new AiAgent)->getTable())->restrictOnDelete();
            $table->string('agent_code', 50);
            $table->foreignUuid('school_id')->nullable()->index()->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->uuid('credit_account_id')->nullable();
            $table->foreignUuid('initiated_by')->nullable()->constrained(table: 'users')->nullOnDelete();
            $table->foreignUuid('student_id')->nullable()->constrained(table: 'users')->nullOnDelete();
            $table->string('subject_type', 255)->nullable();
            $table->uuid('subject_id')->nullable();
            $table->string('status', 25)->default(AiTaskStatus::Queued->value);
            $table->text('error')->nullable();
            $table->boolean('confirm_required')->default(false);
            $table->foreignUuid('confirmed_by')->nullable()->constrained(table: 'users')->nullOnDelete();
            $table->timestampTz('confirmed_at')->nullable();
            $table->string('rejected_reason')->nullable();
            $table->string('model', 100)->nullable();
            $table->integer('tokens_in')->nullable();
            $table->integer('tokens_out')->nullable();
            $table->integer('latency_ms')->nullable();
            $table->decimal('estimate', total: 12, places: 4)->default(0);
            $table->decimal('credits_cost', total: 12, places: 4)->default(0);
            $table->string('external_session_id', 100)->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
            $table->index(['school_id', 'created_at'], 'ai_tasks_school_created_idx');
            $table->index(['agent_id', 'status'], 'ai_tasks_agent_status_idx');
            $table->index(['subject_type', 'subject_id'], 'ai_tasks_subject_morph_idx');
            $table->index(['status', 'started_at'], 'ai_tasks_status_started_idx');
        });

        $statuses = $this->enumValues(AiTaskStatus::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_tasks_status_domain CHECK (status IN ({$statuses}))");
        DB::statement('ALTER TABLE ai_tasks ADD CONSTRAINT ai_tasks_credit_account_xor CHECK (credits_cost = 0 OR credit_account_id IS NOT NULL)');
        DB::statement("CREATE INDEX ai_tasks_gate_idx ON {$this->table()} (credit_account_id, created_at) INCLUDE (estimate) WHERE status IN ('queued','running','awaiting_confirmation')");
        DB::statement("CREATE UNIQUE INDEX ai_tasks_active_subject_uniq ON {$this->table()} (agent_code, subject_type, subject_id) WHERE status IN ('queued','running','awaiting_confirmation','confirmed') AND subject_id IS NOT NULL");
        DB::statement("CREATE INDEX ai_tasks_prescreen_idx ON {$this->table()} (subject_type, subject_id) WHERE agent_code IN ('moderation','crisis')");
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        foreach ([
            'mod_reports' => 'mod_reports_ai_task_id_foreign',
            'msg_moderation_records' => 'msg_moderation_records_ai_task_id_foreign',
            'msg_held_messages' => 'msg_held_messages_ai_task_id_foreign',
            'soc_post_meta' => 'soc_post_meta_ai_task_id_foreign',
            'cnt_scripts' => 'cnt_scripts_ai_task_id_foreign',
            'vid_storyboards' => 'vid_storyboards_ai_task_id_foreign',
            'vid_generation_jobs' => 'vid_generation_jobs_ai_task_id_foreign',
            'mkt_submissions' => 'mkt_submissions_ai_task_id_foreign',
        ] as $table => $constraint) {
            if (Schema::hasTable($table)) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$constraint}");
            }
        }

        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new AiTask)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};

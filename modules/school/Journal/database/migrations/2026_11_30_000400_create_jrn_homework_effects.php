<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jrn_homework_effects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->uuid('submission_id');
            $table->uuid('decision_operation_id');
            $table->string('decision_kind', 32);
            $table->string('state', 32);
            $table->uuid('mark_id')->nullable();
            $table->string('archive_idempotency_key', 128)->nullable();
            $table->integer('attempt_count')->default(0);
            $table->timestampTz('next_retry_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['school_id', 'decision_operation_id'], 'jrn_homework_effects_school_decision_uniq');
            $table->index(['school_id', 'submission_id'], 'jrn_homework_effects_school_submission_idx');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE jrn_homework_effects
                ADD CONSTRAINT jrn_homework_effects_decision_kind_chk
                CHECK (decision_kind IN ('feedback_only', 'return_for_revision', 'record_official_mark', 'review_and_return', 'confirm_ai_check'))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE jrn_homework_effects
                ADD CONSTRAINT jrn_homework_effects_state_chk
                CHECK (state IN ('pending_local', 'mark_recorded', 'archive_pending', 'archive_completed', 'archive_failed'))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE jrn_homework_effects
                ADD CONSTRAINT jrn_homework_effects_attempt_count_chk
                CHECK (attempt_count >= 0)
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE jrn_homework_effects
                ADD CONSTRAINT jrn_homework_effects_archive_key_chk
                CHECK (
                    (state IN ('archive_pending', 'archive_completed', 'archive_failed') AND archive_idempotency_key IS NOT NULL AND length(trim(archive_idempotency_key)) > 0)
                    OR state IN ('pending_local', 'mark_recorded')
                )
        SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX jrn_homework_effects_archive_sweep_idx
                ON jrn_homework_effects (next_retry_at, id)
                WHERE state = 'archive_pending'
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('jrn_homework_effects');
    }
};

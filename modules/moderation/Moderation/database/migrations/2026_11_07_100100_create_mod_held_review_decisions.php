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
        Schema::create('mod_held_review_admissions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('caller_service', 40);
            $table->uuid('command_id');
            $table->string('operation', 20);
            $table->uuid('actor_id');
            $table->uuid('school_id')->nullable()->index();
            $table->string('input_hash', 64);
            $table->jsonb('target_tuple');
            $table->string('status', 20)->default('admitted');
            $table->uuid('decision_id')->nullable();
            $table->timestampTz('created_at');

            $table->unique(['caller_service', 'command_id'], 'mod_held_review_admissions_caller_command_uniq');
        });

        Schema::create('mod_held_review_decisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('command_id');
            $table->string('caller_service', 40);
            $table->string('operation', 20);
            $table->string('decision_kind', 20)->default('human');
            $table->uuid('actor_id');
            $table->uuid('school_id')->nullable()->index();
            $table->string('owner', 40);
            $table->string('object_type', 80);
            $table->string('object_id', 120);
            $table->bigInteger('object_revision');
            $table->string('content_hash', 64);
            $table->foreignUuid('prescreen_id')->constrained('mod_prescreen_verdicts')->restrictOnDelete();
            $table->foreignUuid('held_id')->constrained('mod_held_content')->restrictOnDelete();
            $table->uuid('case_id')->nullable();
            $table->unsignedInteger('policy_version');
            $table->unsignedInteger('before_verdict_revision');
            $table->unsignedInteger('after_verdict_revision');
            $table->string('disposition', 20);
            $table->string('reason_code', 64)->nullable();
            $table->text('reason_note')->nullable();
            $table->uuid('predecessor_decision_id')->nullable();
            $table->uuid('superseded_by_decision_id')->nullable();
            $table->string('authority_issuer', 80);
            $table->string('authority_policy_version', 64);
            $table->string('authority_grant_version', 64);
            $table->string('authority_assignment_ref', 120)->nullable();
            $table->string('authority_receipt_ref', 160);
            $table->string('input_hash', 64);
            $table->jsonb('receipt');
            $table->timestampTz('committed_at');

            $table->unique(['caller_service', 'command_id'], 'mod_held_review_decisions_caller_command_uniq');
            $table->index(['prescreen_id', 'after_verdict_revision']);
            $table->index(['held_id', 'committed_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                ALTER TABLE mod_held_review_admissions
                    ADD CONSTRAINT mod_held_review_admissions_status_chk CHECK (
                        status IN ('admitted', 'committed')
                        AND operation IN ('decide', 'correct', 'revoke')
                        AND ((status = 'admitted' AND decision_id IS NULL) OR (status = 'committed' AND decision_id IS NOT NULL))
                    )
            SQL);

            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION mod_held_review_admission_custody() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'mod_held_review_admissions custody rows are immutable';
                    END IF;

                    IF OLD.status <> 'admitted'
                        OR NEW.status <> 'committed'
                        OR NEW.decision_id IS NULL
                        OR NEW.id IS DISTINCT FROM OLD.id
                        OR NEW.caller_service IS DISTINCT FROM OLD.caller_service
                        OR NEW.command_id IS DISTINCT FROM OLD.command_id
                        OR NEW.operation IS DISTINCT FROM OLD.operation
                        OR NEW.actor_id IS DISTINCT FROM OLD.actor_id
                        OR NEW.school_id IS DISTINCT FROM OLD.school_id
                        OR NEW.input_hash IS DISTINCT FROM OLD.input_hash
                        OR NEW.target_tuple IS DISTINCT FROM OLD.target_tuple
                        OR NEW.created_at IS DISTINCT FROM OLD.created_at
                    THEN
                        RAISE EXCEPTION 'mod_held_review_admissions custody rows only allow admitted->committed transition';
                    END IF;

                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql
            SQL);

            DB::statement(<<<'SQL'
                CREATE TRIGGER mod_held_review_admission_custody_trg
                    BEFORE UPDATE OR DELETE ON mod_held_review_admissions
                    FOR EACH ROW EXECUTE FUNCTION mod_held_review_admission_custody()
            SQL);

            DB::statement(<<<'SQL'
                ALTER TABLE mod_held_review_decisions
                    ADD CONSTRAINT mod_held_review_decisions_domain_chk CHECK (
                        decision_kind = 'human'
                        AND operation IN ('decide', 'correct', 'revoke')
                        AND disposition IN ('allow', 'reject', 'revoke')
                        AND after_verdict_revision = before_verdict_revision + 1
                        AND (disposition = 'allow' OR (reason_code IS NOT NULL AND btrim(reason_code) <> '' AND reason_note IS NOT NULL AND btrim(reason_note) <> ''))
                    )
            SQL);

            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION mod_held_review_decision_custody() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'mod_held_review_decisions custody rows are immutable';
                    END IF;

                    IF OLD.superseded_by_decision_id IS NOT NULL
                        OR NEW.superseded_by_decision_id IS NULL
                        OR NEW.id IS DISTINCT FROM OLD.id
                        OR NEW.command_id IS DISTINCT FROM OLD.command_id
                        OR NEW.caller_service IS DISTINCT FROM OLD.caller_service
                        OR NEW.operation IS DISTINCT FROM OLD.operation
                        OR NEW.decision_kind IS DISTINCT FROM OLD.decision_kind
                        OR NEW.actor_id IS DISTINCT FROM OLD.actor_id
                        OR NEW.school_id IS DISTINCT FROM OLD.school_id
                        OR NEW.owner IS DISTINCT FROM OLD.owner
                        OR NEW.object_type IS DISTINCT FROM OLD.object_type
                        OR NEW.object_id IS DISTINCT FROM OLD.object_id
                        OR NEW.object_revision IS DISTINCT FROM OLD.object_revision
                        OR NEW.content_hash IS DISTINCT FROM OLD.content_hash
                        OR NEW.prescreen_id IS DISTINCT FROM OLD.prescreen_id
                        OR NEW.held_id IS DISTINCT FROM OLD.held_id
                        OR NEW.case_id IS DISTINCT FROM OLD.case_id
                        OR NEW.policy_version IS DISTINCT FROM OLD.policy_version
                        OR NEW.before_verdict_revision IS DISTINCT FROM OLD.before_verdict_revision
                        OR NEW.after_verdict_revision IS DISTINCT FROM OLD.after_verdict_revision
                        OR NEW.disposition IS DISTINCT FROM OLD.disposition
                        OR NEW.reason_code IS DISTINCT FROM OLD.reason_code
                        OR NEW.reason_note IS DISTINCT FROM OLD.reason_note
                        OR NEW.predecessor_decision_id IS DISTINCT FROM OLD.predecessor_decision_id
                        OR NEW.authority_issuer IS DISTINCT FROM OLD.authority_issuer
                        OR NEW.authority_policy_version IS DISTINCT FROM OLD.authority_policy_version
                        OR NEW.authority_grant_version IS DISTINCT FROM OLD.authority_grant_version
                        OR NEW.authority_assignment_ref IS DISTINCT FROM OLD.authority_assignment_ref
                        OR NEW.authority_receipt_ref IS DISTINCT FROM OLD.authority_receipt_ref
                        OR NEW.input_hash IS DISTINCT FROM OLD.input_hash
                        OR NEW.receipt IS DISTINCT FROM OLD.receipt
                        OR NEW.committed_at IS DISTINCT FROM OLD.committed_at
                    THEN
                        RAISE EXCEPTION 'mod_held_review_decisions custody rows are immutable except linking superseded_by_decision_id';
                    END IF;

                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql
            SQL);

            DB::statement(<<<'SQL'
                CREATE TRIGGER mod_held_review_decision_custody_trg
                    BEFORE UPDATE OR DELETE ON mod_held_review_decisions
                    FOR EACH ROW EXECUTE FUNCTION mod_held_review_decision_custody()
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS mod_held_review_decision_custody_trg ON mod_held_review_decisions');
            DB::statement('DROP FUNCTION IF EXISTS mod_held_review_decision_custody()');
            DB::statement('DROP TRIGGER IF EXISTS mod_held_review_admission_custody_trg ON mod_held_review_admissions');
            DB::statement('DROP FUNCTION IF EXISTS mod_held_review_admission_custody()');
        }

        Schema::dropIfExists('mod_held_review_decisions');
        Schema::dropIfExists('mod_held_review_admissions');
    }
};

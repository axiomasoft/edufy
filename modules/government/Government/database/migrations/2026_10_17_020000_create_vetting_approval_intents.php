<?php

declare(strict_types=1);

use Government\Domain\Models\VettingApprovalIntent;
use Government\Domain\Models\VettingCommand;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create((new VettingApprovalIntent)->getTable(), function (Blueprint $table): void {
            $table->string('caller_service', 63);
            $table->uuid('operation_id');
            $table->uuid('actor_account_id');
            $table->uuid('verification_id');
            $table->uuid('ministry_id');
            $table->unsignedInteger('basis_revision');
            $table->jsonb('snapshot');
            $table->jsonb('approval');
            $table->jsonb('file_version_ids');
            $table->char('input_hash', 64);
            $table->uuid('prepared_operation_id')->unique();
            $table->char('prepare_input_hash', 64);
            $table->string('state', 32)->default('prepare_unknown');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('retain_until');
            $table->timestampsTz();
            $table->primary(['caller_service', 'operation_id']);
        });
        Schema::create((new VettingCommand)->getTable(), function (Blueprint $table): void {
            $table->string('caller_service', 63);
            $table->uuid('operation_id');
            $table->char('input_hash', 64);
            $table->string('authorization_binding', 160);
            $table->unsignedSmallInteger('http_status');
            $table->jsonb('response_body');
            $table->timestampTz('retain_until');
            $table->timestampTz('created_at');
            $table->primary(['caller_service', 'operation_id']);
        });
        DB::unprepared(<<<'SQL'
ALTER TABLE gov_vetting_approval_intents ADD CONSTRAINT gov_vetting_intent_shape CHECK (
    caller_service = 'identity' AND basis_revision >= 0 AND jsonb_typeof(snapshot) = 'object'
    AND jsonb_typeof(approval) = 'object' AND jsonb_typeof(file_version_ids) = 'array'
    AND jsonb_array_length(file_version_ids) = 1 AND input_hash ~ '^[0-9a-f]{64}$'
    AND prepare_input_hash ~ '^[0-9a-f]{64}$' AND retain_until >= created_at + interval '30 days'
    AND state IN ('prepare_unknown','prepared','conflict','expired','approved')
    AND (state NOT IN ('prepared','expired','approved') OR expires_at IS NOT NULL)
);
ALTER TABLE gov_vetting_commands ADD CONSTRAINT gov_vetting_command_terminal CHECK (
    jsonb_typeof(response_body) = 'object' AND http_status BETWEEN 200 AND 499
    AND input_hash ~ '^[0-9a-f]{64}$' AND retain_until >= created_at + interval '30 days'
);
CREATE OR REPLACE FUNCTION gov_vetting_intent_custody() RETURNS trigger LANGUAGE plpgsql AS $body$
BEGIN
    IF TG_OP = 'DELETE' OR TG_TABLE_NAME = 'gov_vetting_commands' THEN
        RAISE EXCEPTION 'vetting intent/result custody is immutable and cannot be deleted';
    END IF;
    IF (to_jsonb(NEW) - ARRAY['state','expires_at','updated_at']) IS DISTINCT FROM
       (to_jsonb(OLD) - ARRAY['state','expires_at','updated_at'])
       OR (OLD.expires_at IS NOT NULL AND NEW.expires_at IS DISTINCT FROM OLD.expires_at)
       OR (OLD.state IN ('conflict','expired','approved') AND NEW.state IS DISTINCT FROM OLD.state)
       OR (OLD.state = 'prepared' AND NEW.state = 'prepare_unknown') THEN
        RAISE EXCEPTION 'immutable vetting intent binding/custody';
    END IF;
    RETURN NEW;
END;
$body$;
CREATE TRIGGER gov_vetting_intent_custody BEFORE UPDATE OR DELETE ON gov_vetting_approval_intents
    FOR EACH ROW EXECUTE FUNCTION gov_vetting_intent_custody();
CREATE TRIGGER gov_vetting_command_custody BEFORE UPDATE OR DELETE ON gov_vetting_commands
    FOR EACH ROW EXECUTE FUNCTION gov_vetting_intent_custody();
CREATE TRIGGER k1_canonical_reference_vetting_intent BEFORE INSERT OR UPDATE ON gov_vetting_approval_intents
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('actor_account_id');
SQL);
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            // DDL locks and validated constraints refuse pending AND used custody, even beyond retention.
            DB::statement('ALTER TABLE gov_vetting_approval_intents ADD CONSTRAINT gov_vetting_intent_custody_rollback CHECK (false)');
            DB::statement('ALTER TABLE gov_vetting_commands ADD CONSTRAINT gov_vetting_command_custody_rollback CHECK (false)');
            Schema::drop((new VettingCommand)->getTable());
            Schema::drop((new VettingApprovalIntent)->getTable());
            DB::statement('DROP FUNCTION gov_vetting_intent_custody()');
        });
    }
};

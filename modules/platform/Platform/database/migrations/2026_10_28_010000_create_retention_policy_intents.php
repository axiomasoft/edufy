<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Platform\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        Schema::create('retention_policy_intents', function (Blueprint $table): void {
            $table->uuid('operation_id')->primary();
            $table->uuid('school_id');
            $table->string('policy_key', 120);
            $table->char('batch_hash', 64);
            $table->integer('retention_days');
            $table->jsonb('scope_ids');
            $table->jsonb('guards');
            $table->string('status', 20)->default('in_flight');
            $table->timestampTz('created_at');
            $table->timestampTz('completed_at')->nullable();
            $table->char('completion_receipt_hash', 64)->nullable();
            $table->index(['school_id', 'operation_id']);
        });
        DB::unprepared(<<<'SQL'
ALTER TABLE retention_policy_intents ADD CONSTRAINT retention_policy_intent_shape CHECK (
    retention_days > 0 AND policy_key <> '' AND batch_hash ~ '^[0-9a-f]{64}$'
    AND jsonb_typeof(scope_ids) = 'object' AND scope_ids->>'school' IS NOT NULL AND scope_ids->>'school' = school_id::text
    AND scope_ids - ARRAY['school', 'region', 'country']::text[] = '{}'::jsonb
    AND jsonb_typeof(guards) = 'array' AND jsonb_array_length(guards) BETWEEN 1 AND 32
    AND ((status = 'in_flight' AND completed_at IS NULL AND completion_receipt_hash IS NULL)
      OR (status IN ('completed', 'not_executed') AND completed_at IS NOT NULL
          AND completion_receipt_hash IS NOT NULL AND completion_receipt_hash ~ '^[0-9a-f]{64}$'))
);
CREATE INDEX retention_policy_intent_active_guards ON retention_policy_intents USING gin (guards)
    WHERE status = 'in_flight';
CREATE INDEX retention_policy_intent_active_school ON retention_policy_intents (school_id)
    WHERE status = 'in_flight';

-- The statement lock precedes tuple locks and serializes acquisition, completion and every owner writer.
CREATE TRIGGER retention_policy_intent_lock BEFORE INSERT OR UPDATE OR DELETE ON retention_policy_intents
    FOR EACH STATEMENT EXECUTE FUNCTION set_change_seq_lock();
CREATE TRIGGER retention_policy_ancestry_lock BEFORE INSERT OR UPDATE OR DELETE ON set_scope_ancestry
    FOR EACH STATEMENT EXECUTE FUNCTION set_change_seq_lock();
CREATE TRIGGER retention_policy_levels_lock BEFORE INSERT OR UPDATE OR DELETE ON set_scope_levels
    FOR EACH STATEMENT EXECUTE FUNCTION set_change_seq_lock();

CREATE OR REPLACE FUNCTION retention_policy_intent_custody() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Retention intent identity must be retained' USING ERRCODE = '55000';
    END IF;
    IF current_setting('transaction_isolation') <> 'read committed' THEN
        RAISE EXCEPTION 'Retention intent writes require read committed' USING ERRCODE = '40001';
    END IF;
    IF TG_OP = 'UPDATE' AND (
        (to_jsonb(NEW) - ARRAY['status', 'completed_at', 'completion_receipt_hash']::text[])
          IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['status', 'completed_at', 'completion_receipt_hash']::text[])
        OR (OLD.status <> 'in_flight' AND NEW IS DISTINCT FROM OLD)
    ) THEN
        RAISE EXCEPTION 'Retention intent identity, scope and terminal outcome are immutable' USING ERRCODE = '55000';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER retention_policy_intent_custody BEFORE INSERT OR UPDATE OR DELETE ON retention_policy_intents
    FOR EACH ROW EXECUTE FUNCTION retention_policy_intent_custody();

CREATE OR REPLACE FUNCTION retention_policy_intent_guard() RETURNS trigger LANGUAGE plpgsql VOLATILE AS $$
DECLARE
    affected text[] := ARRAY[]::text[];
    previous jsonb;
    following jsonb;
    item jsonb;
BEGIN
    -- An older repeatable-read snapshot could miss a committed intent after waiting for the statement lock.
    IF current_setting('transaction_isolation') <> 'read committed' THEN
        RAISE EXCEPTION 'Retention policy writes require read committed' USING ERRCODE = '40001';
    END IF;
    IF TG_OP <> 'INSERT' THEN previous := to_jsonb(OLD); END IF;
    IF TG_OP <> 'DELETE' THEN following := to_jsonb(NEW); END IF;
    FOREACH item IN ARRAY ARRAY[previous, following] LOOP
        IF item IS NULL THEN CONTINUE; END IF;
        CASE TG_TABLE_NAME
            WHEN 'set_values' THEN
                affected := array_append(affected, 'value:' || (item->>'definition_key') || ':' ||
                    (item->>'scope_level') || ':' || coalesce(item->>'scope_id', 'platform'));
            WHEN 'set_definitions' THEN
                affected := array_append(affected, 'definition:' || (item->>'key'));
            WHEN 'set_scope_levels' THEN
                affected := array_append(affected, 'level:' || (item->>'key'));
            WHEN 'set_scope_ancestry' THEN
                affected := array_append(affected, 'ancestry:' || (item->>'child_level') || ':' || (item->>'child_id'));
        END CASE;
    END LOOP;
    -- VOLATILE SPI reads see intents committed while this statement waited for settings-catalog.
    IF EXISTS (SELECT 1 FROM retention_policy_intents WHERE status = 'in_flight' AND guards ?| affected) THEN
        RAISE EXCEPTION 'Retention policy write blocked by in-flight intent' USING ERRCODE = '55P03';
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER retention_policy_intent_guard BEFORE INSERT OR UPDATE OR DELETE ON set_values
    FOR EACH ROW EXECUTE FUNCTION retention_policy_intent_guard();
CREATE TRIGGER retention_policy_intent_guard BEFORE INSERT OR UPDATE OR DELETE ON set_definitions
    FOR EACH ROW EXECUTE FUNCTION retention_policy_intent_guard();
CREATE TRIGGER retention_policy_intent_guard BEFORE INSERT OR UPDATE OR DELETE ON set_scope_levels
    FOR EACH ROW EXECUTE FUNCTION retention_policy_intent_guard();
CREATE TRIGGER retention_policy_intent_guard BEFORE INSERT OR UPDATE OR DELETE ON set_scope_ancestry
    FOR EACH ROW EXECUTE FUNCTION retention_policy_intent_guard();

CREATE OR REPLACE FUNCTION retention_policy_intent_truncate_guard() RETURNS trigger LANGUAGE plpgsql VOLATILE AS $$
BEGIN
    PERFORM pg_advisory_xact_lock(hashtextextended('settings-catalog', 0));
    IF current_setting('transaction_isolation') <> 'read committed' THEN
        RAISE EXCEPTION 'Retention policy writes require read committed' USING ERRCODE = '40001';
    END IF;
    IF EXISTS (SELECT 1 FROM retention_policy_intents WHERE status = 'in_flight' OR TG_TABLE_NAME = 'retention_policy_intents') THEN
        RAISE EXCEPTION 'Retention intent custody prevents truncate' USING ERRCODE = '55000';
    END IF;
    RETURN NULL;
END $$;
SQL);
        foreach (['set_values', 'set_definitions', 'set_scope_levels', 'set_scope_ancestry', 'retention_policy_intents'] as $table) {
            DB::statement("CREATE TRIGGER retention_policy_intent_truncate BEFORE TRUNCATE ON {$table}
                FOR EACH STATEMENT EXECUTE FUNCTION retention_policy_intent_truncate_guard()");
        }
    }

    public function down(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        // Rollback must never discard unresolved custody or the identities needed for terminal retries.
        DB::statement('ALTER TABLE retention_policy_intents ADD CONSTRAINT retention_intent_custody_requires_empty CHECK (false)');
        foreach (['set_values', 'set_definitions', 'set_scope_levels', 'set_scope_ancestry', 'retention_policy_intents'] as $table) {
            DB::statement("DROP TRIGGER IF EXISTS retention_policy_intent_truncate ON {$table}");
            DB::statement("DROP TRIGGER IF EXISTS retention_policy_intent_guard ON {$table}");
        }
        DB::unprepared('DROP TRIGGER retention_policy_ancestry_lock ON set_scope_ancestry;
            DROP TRIGGER retention_policy_levels_lock ON set_scope_levels;
            DROP FUNCTION retention_policy_intent_guard();
            DROP FUNCTION retention_policy_intent_truncate_guard()');
        Schema::drop('retention_policy_intents');
        DB::statement('DROP FUNCTION retention_policy_intent_custody()');
    }
};

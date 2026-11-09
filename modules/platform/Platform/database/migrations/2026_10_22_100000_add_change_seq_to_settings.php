<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Platform\Infrastructure\Composition\OwnerAdmission;

/**
 * S3 (settings-invariants): one global monotonic change sequence for every effective change of a setting value
 * or definition. Triggers keep it writer-independent; a forgotten value leaves a tombstone so the snapshot
 * version still grows when an override disappears.
 */
return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        DB::statement('CREATE SEQUENCE set_change_seq');
        // Snapshot versions were revisions of set_value_revisions: continue above them so stored consumer versions never regress.
        DB::statement("SELECT setval('set_change_seq', GREATEST((SELECT last_value FROM set_value_revisions), 1))");
        DB::statement('ALTER TABLE set_values ADD COLUMN change_seq bigint');
        DB::statement('ALTER TABLE set_definitions ADD COLUMN change_seq bigint');
        DB::statement("UPDATE set_values SET change_seq = nextval('set_change_seq')");
        DB::statement("UPDATE set_definitions SET change_seq = nextval('set_change_seq')");
        DB::statement("ALTER TABLE set_values ALTER COLUMN change_seq SET DEFAULT nextval('set_change_seq'), ALTER COLUMN change_seq SET NOT NULL");
        DB::statement("ALTER TABLE set_definitions ALTER COLUMN change_seq SET DEFAULT nextval('set_change_seq'), ALTER COLUMN change_seq SET NOT NULL");
        // Owned by a column so migrate:fresh (drops tables only) also drops the sequence.
        DB::statement('ALTER SEQUENCE set_change_seq OWNED BY set_definitions.change_seq');
        DB::statement('CREATE TABLE set_value_tombstones (definition_key varchar(80) NOT NULL, scope_type varchar(63), scope_id uuid, change_seq bigint NOT NULL, CONSTRAINT set_value_tombstones_uniq UNIQUE NULLS NOT DISTINCT (definition_key, scope_type, scope_id))');
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION set_change_seq_bump() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'UPDATE' AND (to_jsonb(NEW) - 'updated_at' - 'change_seq') = (to_jsonb(OLD) - 'updated_at' - 'change_seq') THEN
        NEW.change_seq := OLD.change_seq;
    ELSE
        NEW.change_seq := nextval('set_change_seq');
    END IF;
    RETURN NEW;
END $$;
CREATE OR REPLACE FUNCTION set_value_tombstone() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO set_value_tombstones (definition_key, scope_type, scope_id, change_seq)
    VALUES (OLD.definition_key, OLD.scope_type, OLD.scope_id, nextval('set_change_seq'))
    ON CONFLICT ON CONSTRAINT set_value_tombstones_uniq DO UPDATE SET change_seq = EXCLUDED.change_seq;
    RETURN OLD;
END $$;
CREATE TRIGGER set_values_change_seq BEFORE INSERT OR UPDATE ON set_values FOR EACH ROW EXECUTE FUNCTION set_change_seq_bump();
CREATE TRIGGER set_definitions_change_seq BEFORE INSERT OR UPDATE ON set_definitions FOR EACH ROW EXECUTE FUNCTION set_change_seq_bump();
CREATE TRIGGER set_values_tombstone AFTER DELETE ON set_values FOR EACH ROW EXECUTE FUNCTION set_value_tombstone();
SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        DB::unprepared('DROP TRIGGER IF EXISTS set_values_tombstone ON set_values; DROP TRIGGER IF EXISTS set_definitions_change_seq ON set_definitions; DROP TRIGGER IF EXISTS set_values_change_seq ON set_values; DROP FUNCTION IF EXISTS set_value_tombstone(); DROP FUNCTION IF EXISTS set_change_seq_bump(); DROP TABLE IF EXISTS set_value_tombstones');
        // set_values default depends on the sequence owned by set_definitions.change_seq: drop it first.
        DB::statement('ALTER TABLE set_values DROP COLUMN IF EXISTS change_seq');
        DB::statement('ALTER TABLE set_definitions DROP COLUMN IF EXISTS change_seq');
        DB::statement('DROP SEQUENCE IF EXISTS set_change_seq');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Platform\Infrastructure\Composition\OwnerAdmission;

/** Commit order must agree with sequence order, including direct owner SQL and tombstone writes. */
return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        // A statement trigger runs before tuple locks, defaults and the row-level change_seq triggers. All
        // settings writers share the application's first lock and retain it until their outer transaction ends.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION set_change_seq_lock() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    PERFORM pg_advisory_xact_lock(hashtextextended('settings-catalog', 0));
    RETURN NULL;
END $$;
CREATE TRIGGER set_values_change_seq_lock BEFORE INSERT OR UPDATE OR DELETE ON set_values
    FOR EACH STATEMENT EXECUTE FUNCTION set_change_seq_lock();
CREATE TRIGGER set_definitions_change_seq_lock BEFORE INSERT OR UPDATE OR DELETE ON set_definitions
    FOR EACH STATEMENT EXECUTE FUNCTION set_change_seq_lock();
SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        DB::unprepared('DROP TRIGGER IF EXISTS set_values_change_seq_lock ON set_values;
            DROP TRIGGER IF EXISTS set_definitions_change_seq_lock ON set_definitions;
            DROP FUNCTION IF EXISTS set_change_seq_lock()');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * A3.2: a transaction-local setting (`edufy.statement_purge_id`) is not an actor — any runtime session can set it.
 * The purge exemption of the immutability trigger additionally requires the session LOGIN to be the schema's
 * maintenance role (`<schema>_maintenance`, tools/bin/db). Where that role does not exist (a database without the
 * role model, e.g. a guarded test database) only a superuser session may purge. Otherwise the function is unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared($this->function(actor: <<<'SQL'
            AND (CASE WHEN EXISTS (SELECT 1 FROM pg_roles WHERE rolname = TG_TABLE_SCHEMA || '_maintenance')
                      THEN pg_has_role(session_user, TG_TABLE_SCHEMA || '_maintenance', 'MEMBER')
                      ELSE COALESCE((SELECT rolsuper FROM pg_roles WHERE rolname = session_user), false) END)
SQL));
    }

    public function down(): void
    {
        DB::unprepared($this->function(actor: ''));
    }

    private function function(string $actor): string
    {
        return <<<SQL
CREATE OR REPLACE FUNCTION jrn_statement_immutable() RETURNS trigger LANGUAGE plpgsql AS \$\$
BEGIN
    IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'jrn_finalized_statement_entries' AND pg_trigger_depth() > 1
       AND (to_jsonb(NEW)->>'mark_id') IS NULL AND (to_jsonb(OLD)->>'mark_id') IS NOT NULL
       AND (to_jsonb(NEW) - 'mark_id') = (to_jsonb(OLD) - 'mark_id') THEN
        RETURN NEW;
    END IF;
    IF TG_OP = 'DELETE' AND current_setting('edufy.statement_purge_id', true) = (CASE TG_TABLE_NAME WHEN 'jrn_finalized_statement_entries' THEN to_jsonb(OLD)->>'statement_id' ELSE OLD.id::text END)
       {$actor} THEN
        RETURN OLD;
    END IF;
    RAISE EXCEPTION 'Finalized statement is immutable';
END;
\$\$;
SQL;
    }
};

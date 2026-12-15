<?php

declare(strict_types=1);

use Files\Infrastructure\Composition\FilesRunDatabase;
use Files\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('files.migrations.execute');
        // migrate:fresh leaves the previous definer in place even when the new tables have a different owner.
        if (FilesRunDatabase::admits(DB::connection())) {
            DB::statement('DROP FUNCTION IF EXISTS files.att_track_retiring_permission_scope()');
        }
        // A permission event follows the physical delete inside the same Vaulter transaction.
        // Keep the deleted scope visible only to that transaction until its counter is written.
        DB::unprepared(<<<'SQL'
            CREATE TABLE files.att_retiring_permission_scopes (
                transaction_id xid8 NOT NULL,
                tenant_id uuid NOT NULL,
                scope_key text NOT NULL,
                PRIMARY KEY (transaction_id, tenant_id, scope_key)
            );
            ALTER TABLE files.att_retiring_permission_scopes ENABLE ROW LEVEL SECURITY;
            CREATE POLICY files_read_retiring_scopes ON files.att_retiring_permission_scopes FOR SELECT USING (
                transaction_id = pg_current_xact_id_if_assigned()
                AND tenant_id = nullif(current_setting('vaulter.tenant_id', true), '')::uuid
            );

            CREATE OR REPLACE FUNCTION files.att_track_retiring_permission_scope() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                retired_key text;
            BEGIN
                IF TG_RELID = 'files.att_retiring_permission_scopes'::regclass AND TG_OP = 'INSERT' THEN
                    DELETE FROM files.att_retiring_permission_scopes WHERE transaction_id = NEW.transaction_id
                        AND tenant_id = NEW.tenant_id AND scope_key = NEW.scope_key;
                    RETURN NULL;
                ELSIF TG_RELID = 'files.v_nodes'::regclass AND TG_OP = 'DELETE' THEN
                    retired_key := 'node:' || OLD.id;
                ELSIF TG_RELID = 'files.v_node_grants'::regclass AND TG_OP = 'DELETE' THEN
                    retired_key := 'subject:' || OLD.subject_type || ':' || OLD.subject_id;
                ELSE
                    RAISE EXCEPTION 'Invalid permission scope trigger';
                END IF;
                IF retired_key IS NOT NULL AND OLD.tenant_id IS NOT NULL THEN
                    -- A previous Vaulter operation may already have flushed deferred constraints.
                    SET CONSTRAINTS files.att_clear_retiring_scope DEFERRED;
                    INSERT INTO files.att_retiring_permission_scopes VALUES (pg_current_xact_id(), OLD.tenant_id, retired_key)
                        ON CONFLICT DO NOTHING;
                END IF;
                RETURN NULL;
            END $$;
            CREATE TRIGGER att_retire_node_scope AFTER DELETE ON files.v_nodes
                FOR EACH ROW EXECUTE FUNCTION files.att_track_retiring_permission_scope();
            CREATE TRIGGER att_retire_subject_scope AFTER DELETE ON files.v_node_grants
                FOR EACH ROW EXECUTE FUNCTION files.att_track_retiring_permission_scope();
            CREATE CONSTRAINT TRIGGER att_clear_retiring_scope AFTER INSERT ON files.att_retiring_permission_scopes
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION files.att_track_retiring_permission_scope();
            CREATE POLICY files_retiring_scope ON files.v_collaboration_permission_versions USING (
                EXISTS (SELECT FROM files.att_retiring_permission_scopes r
                        WHERE r.scope_key = v_collaboration_permission_versions.scope_key
                        AND r.transaction_id = pg_current_xact_id_if_assigned()
                        AND r.tenant_id = nullif(current_setting('vaulter.tenant_id', true), '')::uuid)
            );
            SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('files.migrations.execute');
        DB::unprepared(<<<'SQL'
            DROP POLICY files_retiring_scope ON files.v_collaboration_permission_versions;
            DROP TRIGGER att_retire_node_scope ON files.v_nodes;
            DROP TRIGGER att_retire_subject_scope ON files.v_node_grants;
            DROP TABLE files.att_retiring_permission_scopes;
            DROP FUNCTION files.att_track_retiring_permission_scope();
            SQL);
    }
};

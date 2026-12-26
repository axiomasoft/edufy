<?php

declare(strict_types=1);

use Files\Infrastructure\Composition\FilesRunDatabase;
use Files\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Schema\DocumentsSchemaSets;
use Vaulter\Drive\Schema\DriveSchemaSets;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('files.migrations.execute');
        $this->requireFilesSchema();
        if (! in_array(DB::connection()->scalar('SELECT session_user', useReadPdo: false), ['files_migrator', 'files_maintenance'], true)
            && ! FilesRunDatabase::admits(DB::connection())) {
            throw new LogicException('Vaulter installation requires a Files migration login or the disposable database owner.');
        }

        foreach ($this->packageMigrations() as $path) {
            (require $path)->up();
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE files.att_legal_holds (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id uuid NOT NULL,
                drive_id uuid NOT NULL,
                target_kind varchar(16) NOT NULL CHECK (target_kind IN ('drive','subtree','node','file','revision')),
                target_id uuid NOT NULL,
                operation_id uuid NOT NULL UNIQUE,
                reason varchar(64) NOT NULL CHECK (reason IN ('statutory_accounting_402fz','litigation_hold','regulatory_audit')),
                status varchar(16) NOT NULL DEFAULT 'active' CHECK (status IN ('active','released')),
                document_category varchar(40) NOT NULL DEFAULT 'general',
                reporting_year smallint NULL CHECK (reporting_year IS NULL OR reporting_year BETWEEN 2000 AND 2200),
                statutory_floor_until timestamptz NOT NULL,
                hold_until timestamptz NULL,
                applied_by varchar(128) NOT NULL,
                released_by varchar(128) NULL,
                released_at timestamptz NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CHECK (target_kind <> 'drive' OR target_id = drive_id),
                CHECK (hold_until IS NULL OR hold_until >= statutory_floor_until),
                CHECK ((status = 'released') = (released_at IS NOT NULL) AND (released_at IS NULL) = (released_by IS NULL))
            );
            CREATE INDEX att_legal_holds_active_target_idx ON files.att_legal_holds (target_kind, target_id) WHERE status = 'active';
            CREATE INDEX att_legal_holds_active_drive_idx ON files.att_legal_holds (drive_id) WHERE status = 'active';

            CREATE TABLE files.att_document_stream_grants (
                id uuid PRIMARY KEY,
                token_hash char(64) NOT NULL UNIQUE,
                tenant_id uuid NOT NULL,
                drive_id uuid NOT NULL,
                node_id uuid NOT NULL,
                revision_id uuid NOT NULL,
                blob_ref uuid NOT NULL,
                actor_id varchar(191) NOT NULL,
                caller_service varchar(64) NOT NULL,
                purpose varchar(64) NOT NULL,
                mime_type varchar(128) NOT NULL,
                disposition varchar(24) NOT NULL CHECK (disposition IN ('inline','attachment')),
                expires_at timestamptz NOT NULL,
                revoked_at timestamptz NULL,
                created_at timestamptz NOT NULL
            );
            CREATE INDEX att_document_stream_grants_target_idx
                ON files.att_document_stream_grants (tenant_id, drive_id, node_id, revision_id);
            SQL);

        $this->installTenantPolicies();
    }

    public function down(): void
    {
        $error = 'Vaulter schema teardown is forbidden outside the current run-owned disposable database or without an authorized login.';
        try {
            OwnerAdmission::require('files.migrations.execute');
        } catch (Throwable $cause) {
            throw new LogicException($error, previous: $cause);
        }
        if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || ! FilesRunDatabase::admits(DB::connection(), allowMaintenance: true)) {
            throw new LogicException($error);
        }
        $this->requireFilesSchema();

        DB::unprepared('DROP TABLE files.att_document_stream_grants, files.att_legal_holds');
        foreach (array_reverse($this->packageMigrations()) as $path) {
            (require $path)->down();
        }
    }

    private function installTenantPolicies(): void
    {
        $tenant = "nullif(current_setting('vaulter.tenant_id', true), '')::uuid";
        $direct = [
            'v_drives', 'v_nodes', 'v_files', 'v_file_revisions', 'v_scan_policy_states',
            'v_scan_obligations', 'v_scan_backfill_runs', 'v_scan_evidence', 'v_node_grants',
            'v_node_shares', 'v_node_user_states', 'v_upload_sessions', 'v_activity', 'v_drive_change_heads',
            'v_drive_changes', 'v_node_comments', 'v_documents', 'v_document_revisions',
            'att_legal_holds', 'att_document_stream_grants',
        ];
        foreach ($direct as $table) {
            $this->installTenantPolicy($table, "tenant_id = {$tenant}");
        }
        $this->installTenantPolicy('v_derivative_intents', "tenant_id = nullif(current_setting('vaulter.tenant_id', true), '')");

        $children = [
            'v_file_revision_blobs' => ['v_file_revisions', 'file_revision_id'],
            'v_scan_requests' => ['v_scan_obligations', 'obligation_id'],
            'v_upload_parts' => ['v_upload_sessions', 'upload_session_id'],
            'v_document_payloads' => ['v_documents', 'document_id'],
            'v_document_sync_states' => ['v_documents', 'document_id'],
            'v_document_revision_payloads' => ['v_document_revisions', 'revision_id'],
            'v_document_revision_sync_states' => ['v_document_revisions', 'revision_id'],
        ];
        foreach ($children as $table => [$parent, $column]) {
            $this->installTenantPolicy($table, "EXISTS (SELECT FROM files.{$parent} p WHERE p.id = {$table}.{$column} AND p.tenant_id = {$tenant})");
        }
    }

    private function installTenantPolicy(string $table, string $predicate): void
    {
        DB::statement("ALTER TABLE files.{$table} ENABLE ROW LEVEL SECURITY");
        DB::statement("CREATE POLICY files_vaulter_tenant ON files.{$table} USING ({$predicate}) WITH CHECK ({$predicate})");
    }

    private function requireFilesSchema(): void
    {
        if (config('packman.schema.auto_load_migrations') !== false
            || app(VaulterDatabase::class)->connection() !== DB::connection()
            || DB::connection()->scalar('SELECT current_schema()', useReadPdo: false) !== 'files') {
            throw new LogicException('Vaulter migrations require the host-managed files schema on the Files connection.');
        }
    }

    private function packageMigrations(): array
    {
        $paths = [];
        foreach ([...(new DriveSchemaSets)->sets(), ...(new DocumentsSchemaSets)->sets()] as $set) {
            $files = glob($set->path.'/*.php');
            if (! $files) {
                throw new LogicException('Missing Vaulter schema set '.$set->name);
            }
            array_push($paths, ...$files);
        }

        return $paths;
    }
};

<?php

declare(strict_types=1);

use Files\Infrastructure\Composition\FilesRunDatabase;
use Files\Infrastructure\Composition\OwnerAdmission;
use Files\Infrastructure\Tenancy\FilesVaulterCarrierRule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Vaulter\Ai\Core\OfficeServiceProvider;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Documents\DocumentsAiServiceProvider;
use Vaulter\Collaboration\Schema\CollaborationSchemaSets;
use Vaulter\Database\VaulterDatabase;
use Vaulter\EditorPro\Exchange\Schema\ExchangeSchemaSets;
use Vaulter\EditorPro\Review\Schema\ReviewSchemaSets;
use Vaulter\Sheets\Realtime\SheetsRealtimeSchema;
use Vaulter\Sheets\Schema\SheetsSchemaSets;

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
            CREATE TABLE files.v_ai_run_delegations (
                tenant_id uuid NOT NULL,
                run_id uuid NOT NULL REFERENCES files.v_ai_runs(run_id) ON DELETE CASCADE,
                encrypted_record text NOT NULL,
                host_context jsonb,
                turns jsonb NOT NULL DEFAULT '{}',
                PRIMARY KEY (tenant_id, run_id)
            );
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

        foreach ($this->predicates() as $table => $predicate) {
            DB::statement("DROP POLICY files_satellite_tenant ON files.{$table}");
        }
        DB::statement('DROP TABLE files.v_ai_run_delegations');
        foreach (array_reverse($this->packageMigrations()) as $path) {
            (require $path)->down();
        }
    }

    private function installTenantPolicies(): void
    {
        foreach ($this->predicates() as $table => $predicate) {
            DB::statement("ALTER TABLE files.{$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY files_satellite_tenant ON files.{$table} USING ({$predicate}) WITH CHECK ({$predicate})");
        }

        // The carrier permits the shared counter only for PermissionVersions::current
        // after proving that the accompanying drive belongs to the active tenant.
        DB::statement("CREATE POLICY files_permission_vector ON files.v_collaboration_permission_versions FOR SELECT USING (scope_key = 'global' AND EXISTS
            (SELECT FROM files.v_drives d WHERE d.id::text = current_setting('files.permission_drive', true) AND d.tenant_id::text = current_setting('vaulter.tenant_id', true)))");
    }

    private function predicates(): array
    {
        $tenant = "nullif(current_setting('vaulter.tenant_id', true), '')";
        $predicates = array_fill_keys(FilesVaulterCarrierRule::SATELLITE_UUID_TABLES, "tenant_id = {$tenant}::uuid")
            + array_fill_keys(FilesVaulterCarrierRule::SATELLITE_TEXT_TABLES, "tenant_id = {$tenant}");
        foreach (FilesVaulterCarrierRule::SATELLITE_PARENTS as $table => [$parent, $foreignKey, $ownerKey]) {
            $predicates[$table] = "EXISTS (SELECT FROM files.{$parent} p WHERE p.{$ownerKey} = {$table}.{$foreignKey})";
        }
        $predicates['v_ai_run_delegations'] .= ' AND EXISTS (SELECT FROM files.v_ai_runs r WHERE r.run_id = v_ai_run_delegations.run_id AND r.tenant_id = v_ai_run_delegations.tenant_id::text)';
        $platform = DB::connection()->getPdo()->quote(config('files.vaulter.edufy_platform_tenant_uuid'));
        $predicates['v_collaboration_permission_versions'] = "((scope_key = 'global' AND {$tenant} = {$platform})
            OR EXISTS (SELECT FROM files.v_drives d WHERE scope_key = 'drive:' || d.id)
            OR EXISTS (SELECT FROM files.v_nodes n WHERE scope_key = 'node:' || n.id)
            OR EXISTS (SELECT FROM files.v_node_grants g WHERE scope_key = 'subject:' || g.subject_type || ':' || g.subject_id))";

        return $predicates;
    }

    private function requireFilesSchema(): void
    {
        if (config('packman.schema.auto_load_migrations') !== false
            || config('vaulter.ids.host_keys') !== 'uuid'
            || app(OfficeDatabase::class)->connection() !== DB::connection()
            || app(VaulterDatabase::class)->connection() !== DB::connection()
            || DB::connection()->scalar('SELECT current_schema()', useReadPdo: false) !== 'files') {
            throw new LogicException('Vaulter migrations require the host-managed files schema on the Files connection.');
        }
    }

    private function packageMigrations(): array
    {
        $directories = [];
        foreach ([new CollaborationSchemaSets, new ReviewSchemaSets, new ExchangeSchemaSets, new SheetsSchemaSets, new SheetsRealtimeSchema] as $provider) {
            foreach ($provider->sets() as $set) {
                $directories[] = $set->path;
            }
        }
        foreach ([OfficeServiceProvider::class, DocumentsAiServiceProvider::class] as $providerClass) {
            $directories[] = method_exists($providerClass, 'migrationPath')
                ? $providerClass::migrationPath()
                : dirname((string) (new ReflectionClass($providerClass))->getFileName(), 2).'/database/migrations';
        }
        $paths = [];
        foreach ($directories as $directory) {
            $migrations = glob($directory.'/*.php');
            if (! $migrations) {
                throw new LogicException('Missing satellite migrations in '.$directory);
            }
            foreach ($migrations as $path) {
                // These optional tables are outside the host schema and its tenant policies.
                if (! in_array(basename($path), [
                    '0001_01_01_000613_create_v_sheets_workbook_provisions_table.php',
                    '0001_01_01_000710_create_ai_review_projections.php',
                    '0001_01_01_000806_create_review_proposal_mirrors.php',
                ], true)) {
                    $paths[] = $path;
                }
            }
        }

        return $paths;
    }
};

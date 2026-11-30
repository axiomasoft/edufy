<?php

declare(strict_types=1);

use Files\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Schema\MediaSchemaSets;
use Vaulter\Schema\CoreSchemaSets;

return new class extends Migration
{
    public function up(): void
    {
        $this->requireFilesMigrator();
        foreach ($this->packageMigrations() as $path) {
            (require $path)->up();
        }
        $types = DB::select("SELECT column_name, data_type FROM information_schema.columns
            WHERE table_schema = 'files' AND table_name = 'v_blobs' AND column_name IN ('id', 'tenant_id')");
        if (array_column($types, 'data_type') !== ['uuid', 'uuid']) {
            throw new LogicException('Files CAS requires UUID blob and tenant keys.');
        }

        // PostgreSQL backfills existing tuples with the first constant default, even after SET DEFAULT.
        // Holding the migration DDL lock prevents any new upload from acquiring grandfathered status.
        DB::unprepared(<<<'SQL'
            ALTER TABLE files.att_files
                ADD COLUMN vaulter_blob_id uuid REFERENCES files.v_blobs(id) ON DELETE RESTRICT,
                ADD COLUMN scan_status varchar(24) NOT NULL DEFAULT 'legacy_grandfathered'
                    CHECK (scan_status IN ('pending','clean','infected','failed','legacy_grandfathered')),
                ADD COLUMN scanned_at timestamptz,
                ADD COLUMN scanner_key varchar(64),
                ADD COLUMN scanner_version varchar(64);
            ALTER TABLE files.att_files ALTER COLUMN scan_status SET DEFAULT 'pending';
            CREATE INDEX att_files_vaulter_blob_idx ON files.att_files (vaulter_blob_id) WHERE vaulter_blob_id IS NOT NULL;
            ALTER TABLE files.att_uploads ADD COLUMN rejection_reason varchar(32);
            SQL);

        $uuid = "nullif(current_setting('vaulter.tenant_id', true), '')";
        $platform = config('files.vaulter.edufy_platform_tenant_uuid');
        if (!is_string($platform) || !Str::isUuid($platform)) {
            throw new LogicException('Invalid Files installation UUID.');
        }
        $predicates = [
            'v_outbox' => "tenant_id = {$uuid}::uuid",
            'v_blobs' => "tenant_id = {$uuid}::uuid",
            'v_idempotency_keys' => "tenant_kind = 'id' AND tenant_id = {$uuid}",
            'v_outbox_deliveries' => 'EXISTS (SELECT FROM files.v_outbox e WHERE e.event_id = v_outbox_deliveries.event_id AND e.outbox_seq = v_outbox_deliveries.outbox_seq)',
            'v_blob_references' => 'EXISTS (SELECT FROM files.v_blobs b WHERE b.id = v_blob_references.blob_id)',
            'v_outbox_consumers' => $uuid.' = '.DB::connection()->getPdo()->quote(strtolower($platform)),
        ];
        foreach ($predicates as $table => $predicate) {
            DB::statement("ALTER TABLE files.{$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY files_vaulter_tenant ON files.{$table} USING ({$predicate}) WITH CHECK ({$predicate})");
        }
    }

    public function down(): void
    {
        $this->requireFilesMigrator();
        DB::unprepared(<<<'SQL'
            ALTER TABLE files.att_files DROP COLUMN vaulter_blob_id, DROP COLUMN scan_status, DROP COLUMN scanned_at,
                DROP COLUMN scanner_key, DROP COLUMN scanner_version;
            ALTER TABLE files.att_uploads DROP COLUMN rejection_reason;
            SQL);
        foreach (array_reverse($this->packageMigrations()) as $path) {
            (require $path)->down();
        }
    }

    private function requireFilesMigrator(): void
    {
        OwnerAdmission::require('files.migrations.execute');
        if (config('packman.schema.auto_load_migrations') !== false
            || app(VaulterDatabase::class)->connection() !== DB::connection()
            || DB::scalar('SELECT current_schema()') !== 'files' || DB::scalar('SELECT session_user') !== 'files_migrator') {
            throw new LogicException('Vaulter migrations require files_migrator in the files schema.');
        }
    }

    private function packageMigrations(): array
    {
        $paths = [];
        foreach ([...(new CoreSchemaSets)->sets(), ...(new MediaSchemaSets)->sets()] as $set) {
            $files = glob($set->path.'/*.php');
            if (!$files) {
                throw new LogicException('Missing Vaulter schema set '.$set->name);
            }
            array_push($paths, ...$files);
        }
        return $paths;
    }
};

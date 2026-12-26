<?php

declare(strict_types=1);

use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Tariffler\Core\CoreSchemaSets;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Quotas\QuotasSchemaSets;
use Tariffler\Sponsorship\SponsorshipSchemaSets;

return new class extends Migration
{
    private const array TABLES = [
        'trf_assignment_revisions',
        'trf_assignments',
        'trf_authority_heads',
        'trf_binding_windows',
        'trf_capacity_holds',
        'trf_commands',
        'trf_consent_windows',
        'trf_consents',
        'trf_coverages',
        'trf_cutover_journal',
        'trf_decision_snapshots',
        'trf_delivery_receipts',
        'trf_evidence_heads',
        'trf_features',
        'trf_feed_cursors',
        'trf_gauge_samples',
        'trf_grant_freezes',
        'trf_grants',
        'trf_manifest_deliveries',
        'trf_meters',
        'trf_movements',
        'trf_outbox',
        'trf_outbox_sequences',
        'trf_overrides',
        'trf_plan_terms',
        'trf_plan_versions',
        'trf_plans',
        'trf_pool_balances',
        'trf_pool_binding_pools',
        'trf_pool_bindings',
        'trf_pools',
        'trf_reservation_parts',
        'trf_reservations',
        'trf_resolutions',
        'trf_seat_allocations',
        'trf_source_attestations',
        'trf_source_inputs',
        'trf_spaces',
        'trf_stream_windows',
        'trf_usage_allocations',
        'trf_usage_revisions',
        'trf_window_manifests',
        'trf_window_series',
        'trf_window_sources',
        'trf_window_work',
    ];

    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        $db = DB::connection();
        if (config('packman.schema.auto_load_migrations') !== false
            || CentralConnection::name() !== 'commerce'
            || $db->scalar('SELECT current_schema()') !== 'commerce'
            || ! OwnerAdmission::installationLogin($db)) {
            throw new LogicException('Tariffler requires host-managed migrations on the commerce migrator connection.');
        }
        foreach (app('migrator')->paths() as $path) {
            if (preg_match('~/(?:vendor/axiomasoft/|\.private/)tariffler~i', $path)) {
                throw new LogicException('Tariffler package migrations must be host-managed.');
            }
        }

        $db->transaction(function () use ($db): void {
            // migrate:fresh removes tables and triggers but leaves standalone functions.
            if (OwnerAdmission::guardedDatabaseOwner($db)) {
                $this->dropPackageFunctions($db);
            }

            $this->installPackageMigrations();
            $db->unprepared(<<<'SQL'
                CREATE TABLE commerce.trf_delivery_receipts (
                    space_id uuid NOT NULL REFERENCES commerce.trf_spaces(id),
                    consumer_key text NOT NULL,
                    event_id uuid NOT NULL,
                    received_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                    PRIMARY KEY (space_id, consumer_key, event_id)
                );
                CREATE TABLE commerce.trf_feed_cursors (
                    space_id uuid NOT NULL REFERENCES commerce.trf_spaces(id),
                    feed_key text NOT NULL,
                    observed_through bigint NOT NULL CHECK (observed_through >= 0),
                    observed_at timestamptz NOT NULL,
                    PRIMARY KEY (space_id, feed_key)
                );
                CREATE TABLE commerce.trf_manifest_deliveries (
                    space_id uuid NOT NULL REFERENCES commerce.trf_spaces(id),
                    manifest_id uuid NOT NULL,
                    destination text NOT NULL,
                    receipt_ref text NOT NULL,
                    delivered_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                    PRIMARY KEY (space_id, manifest_id, destination)
                );
                CREATE TABLE commerce.trf_evidence_heads (
                    space_id uuid NOT NULL REFERENCES commerce.trf_spaces(id),
                    authority_key text NOT NULL,
                    stream_key text NOT NULL,
                    subject_key text NOT NULL,
                    revision bigint NOT NULL CHECK (revision >= 0),
                    observed_at timestamptz NOT NULL,
                    PRIMARY KEY (space_id, authority_key, stream_key, subject_key)
                );
                CREATE TABLE commerce.trf_cutover_journal (
                    space_id uuid NOT NULL REFERENCES commerce.trf_spaces(id),
                    account_id uuid NOT NULL REFERENCES commerce.bil_credit_accounts(id),
                    writer_owner text NOT NULL CHECK (writer_owner IN ('legacy', 'shadow', 'tariffler')),
                    grant_uuid uuid,
                    rollback_receipt_id uuid UNIQUE,
                    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                    PRIMARY KEY (space_id, account_id)
                )
                SQL);
        });
    }

    public function down(): void
    {
        $error = 'Tariffler teardown requires the current run-owned disposable clean-install database.';
        try {
            OwnerAdmission::require('commerce.migrations.execute');
        } catch (Throwable $cause) {
            throw new LogicException($error, previous: $cause);
        }
        $runId = getenv('TEST_RUN_ID');
        if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || ! is_string($runId)
            || ! preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $runId)) {
            throw new LogicException($error);
        }

        $db = DB::connection();
        $identity = $db->selectOne(<<<'SQL'
            SELECT current_database() AS database_name, shobj_description(oid, 'pg_database') AS marker
            FROM pg_database WHERE datname = current_database()
            SQL);
        if ($identity?->database_name !== 'edufy_clean_'.$runId || $identity->marker !== 'edufy-test-run:'.$runId
            || $db->scalar('SELECT current_schema()') !== 'commerce') {
            throw new LogicException($error);
        }

        $db->transaction(function () use ($db): void {
            $db->unprepared('DROP TABLE IF EXISTS '.implode(', ', array_map(
                static fn (string $table): string => 'commerce.'.$table, self::TABLES,
            )));
            $this->dropPackageFunctions($db);
        });
    }

    private function installPackageMigrations(): void
    {
        $previous = config('tariffler.connection');
        config(['tariffler.connection' => explode('::', DB::getDefaultConnection(), 2)[0]]);
        try {
            foreach ($this->packageMigrations() as $file) {
                (require $file)->up();
            }
        } finally {
            config(['tariffler.connection' => $previous]);
        }
    }

    /** @return list<string> */
    private function packageMigrations(): array
    {
        $files = [];
        foreach ([new CoreSchemaSets, new SponsorshipSchemaSets, new QuotasSchemaSets] as $provider) {
            foreach ($provider->sets() as $set) {
                foreach (glob($set->path.'/*.php') as $path) {
                    $name = basename($path);
                    // Edufy's host schema defines its own trf_delivery_receipts table for DeliveryStore.
                    if ($name === '2026_12_25_000001_create_trf_delivery_receipts.php') {
                        continue;
                    }
                    if (isset($files[$name])) {
                        throw new LogicException("Duplicate Tariffler migration {$name}");
                    }
                    $files[$name] = $path;
                }
            }
        }
        if (! in_array(count($files), [10, 11], true)) {
            throw new LogicException('Unexpected Tariffler migration inventory.');
        }
        ksort($files);

        return array_values($files);
    }

    private function dropPackageFunctions(Connection $db): void
    {
        foreach ($db->select(<<<'SQL'
            SELECT format('commerce.%I(%s)', proname, oidvectortypes(proargtypes)) AS signature
            FROM pg_proc WHERE pronamespace = 'commerce'::regnamespace AND starts_with(proname, 'trf_')
            SQL) as $routine) {
            $db->unprepared('DROP FUNCTION '.$routine->signature);
        }
    }
};

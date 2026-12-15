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
                -- Tariffler accounts for the selected monthly binding. Edufy's edges span
                -- different scopes, so also post the ancestor and daily deltas in this transaction.
                -- Resolve every release, settlement and correction at the original policy position.
                CREATE FUNCTION commerce.trf_delegated_limits() RETURNS trigger LANGUAGE plpgsql AS $$
                DECLARE
                    snap record;
                    cap record;
                    window_id uuid;
                    period_start timestamp;
                    period_end timestamp;
                BEGIN
                    SELECT s.effective_at, s.known_seq, b.assignment_id, b.meter_id, b.coverage_selector
                    INTO snap FROM commerce.trf_reservation_parts p
                    JOIN commerce.trf_reservations r ON (r.space_id,r.id) = (p.space_id,p.reservation_id)
                    JOIN commerce.trf_decision_snapshots s ON (s.space_id,s.id) = (r.space_id,r.snapshot_id)
                    JOIN commerce.trf_pool_bindings b ON b.space_id=s.space_id AND b.id=(s.body->>'binding_id')::uuid
                    WHERE p.space_id=NEW.space_id AND p.id=NEW.reservation_part_id AND b.coverage_selector LIKE 'edge:%';
                    IF NOT FOUND THEN RETURN NEW; END IF;

                    FOR cap IN
                        WITH RECURSIVE edges AS (
                            SELECT coverage_key, from_ref, beneficiary_ref FROM commerce.trf_coverages
                            WHERE space_id=NEW.space_id AND sponsor_assignment_id=snap.assignment_id
                            AND known @> snap.known_seq AND valid @> snap.effective_at AND feature_selector='ai.credits'
                        ), path AS (
                            SELECT * FROM edges WHERE coverage_key=snap.coverage_selector
                            UNION SELECT e.* FROM edges e JOIN path p ON p.from_ref=e.beneficiary_ref
                        )
                        SELECT b.pool_id, coalesce(b.sublimit_key,d.sublimit_key) AS key,
                            coalesce(b.sublimit_minor,d.sublimit_minor) AS amount, b.sublimit_key IS NULL AS daily
                        FROM path p JOIN commerce.trf_pool_bindings b ON b.coverage_selector=p.coverage_key
                        LEFT JOIN commerce.trf_pool_bindings d ON d.space_id=b.space_id AND d.binding_key='daily:'||b.binding_key
                            AND d.known @> snap.known_seq AND d.valid @> snap.effective_at
                        WHERE b.space_id=NEW.space_id AND b.assignment_id=snap.assignment_id AND b.meter_id=snap.meter_id
                            AND b.known @> snap.known_seq AND b.valid @> snap.effective_at
                            AND (b.coverage_selector<>snap.coverage_selector OR b.sublimit_key IS NULL)
                        ORDER BY key
                    LOOP
                        period_start := date_trunc(CASE WHEN cap.daily THEN 'day' ELSE 'month' END,
                            snap.effective_at AT TIME ZONE 'Europe/Moscow');
                        period_end := period_start + CASE WHEN cap.daily THEN interval '1 day' ELSE interval '1 month' END;
                        INSERT INTO commerce.trf_binding_windows AS w
                            (space_id,id,pool_id,sublimit_key,period_key,starts_at,ends_at,calendar_version,limit_minor)
                        VALUES (NEW.space_id,gen_random_uuid(),cap.pool_id,cap.key,
                            to_char(period_start, CASE WHEN cap.daily THEN 'YYYY-MM-DD' ELSE 'YYYY-MM' END),
                            period_start AT TIME ZONE 'Europe/Moscow', period_end AT TIME ZONE 'Europe/Moscow','1',cap.amount)
                        ON CONFLICT (space_id,pool_id,sublimit_key,period_key) DO NOTHING;
                        UPDATE commerce.trf_binding_windows SET held=held+NEW.delta_held, used=used+NEW.delta_used,
                            limit_minor=CASE WHEN NEW.kind='reserve' THEN cap.amount ELSE limit_minor END
                        WHERE space_id=NEW.space_id AND pool_id=cap.pool_id AND sublimit_key=cap.key
                            AND starts_at=period_start AT TIME ZONE 'Europe/Moscow'
                            AND held+used+NEW.delta_held+NEW.delta_used <=
                                CASE WHEN NEW.kind='reserve' THEN cap.amount ELSE limit_minor END
                        RETURNING id INTO window_id;
                        IF NOT FOUND THEN RAISE EXCEPTION 'Delegated limit exceeded' USING ERRCODE='EDQ01'; END IF;
                        INSERT INTO commerce.trf_movements (space_id,effect_key,kind,source_ref,usage_revision_id,
                            binding_window_id,limit_held_delta,limit_used_delta,effective_at)
                        VALUES (NEW.space_id,'edge:'||NEW.effect_key||':'||window_id,NEW.kind,NEW.source_ref,
                            NEW.usage_revision_id,window_id,NEW.delta_held,NEW.delta_used,NEW.effective_at);
                    END LOOP;
                    RETURN NEW;
                END $$;
                CREATE TRIGGER trf_delegated_limits AFTER INSERT ON commerce.trf_movements
                    FOR EACH ROW WHEN (NEW.reservation_part_id IS NOT NULL AND (NEW.delta_held<>0 OR NEW.delta_used<>0))
                    EXECUTE FUNCTION commerce.trf_delegated_limits();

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

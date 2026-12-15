<?php

declare(strict_types=1);

use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->connectionForMigration()->unprepared(<<<'SQL'
            -- Both wallet reads and movement posting use the same policy position and Moscow calendar.
            CREATE OR REPLACE FUNCTION commerce.trf_delegated_caps(
                space uuid, binding uuid, epoch bigint, at_time timestamptz
            ) RETURNS TABLE(pool_id uuid, key text, amount numeric, period_key text, starts_at timestamptz, ends_at timestamptz)
            LANGUAGE sql STABLE AS $$
                WITH RECURSIVE selected AS (
                    SELECT assignment_id, meter_id, coverage_selector FROM commerce.trf_pool_bindings
                    WHERE space_id=space AND id=binding AND coverage_selector LIKE 'edge:%'
                ), edges AS (
                    SELECT coverage_key, from_ref, beneficiary_ref FROM commerce.trf_coverages
                    WHERE space_id=space AND sponsor_assignment_id=(SELECT assignment_id FROM selected)
                        AND known @> epoch AND valid @> at_time AND feature_selector='ai.credits'
                ), path AS (
                    SELECT * FROM edges WHERE coverage_key=(SELECT coverage_selector FROM selected)
                    UNION SELECT e.* FROM edges e JOIN path p ON p.from_ref=e.beneficiary_ref
                ), caps AS (
                    SELECT b.pool_id, coalesce(b.sublimit_key,d.sublimit_key) AS key,
                        coalesce(b.sublimit_minor,d.sublimit_minor) AS amount, b.sublimit_key IS NULL AS daily
                    FROM path p JOIN commerce.trf_pool_bindings b ON b.coverage_selector=p.coverage_key
                    JOIN selected s ON s.assignment_id=b.assignment_id AND s.meter_id=b.meter_id
                    LEFT JOIN commerce.trf_pool_bindings d ON d.space_id=b.space_id AND d.binding_key='daily:'||b.binding_key
                        AND d.known @> epoch AND d.valid @> at_time
                    WHERE b.space_id=space AND b.known @> epoch AND b.valid @> at_time
                        -- Tariffler already charges the selected monthly binding.
                        AND (b.coverage_selector<>s.coverage_selector OR b.sublimit_key IS NULL)
                        AND coalesce(b.sublimit_key,d.sublimit_key) IS NOT NULL
                        AND coalesce(b.sublimit_minor,d.sublimit_minor) IS NOT NULL
                ), periods AS (
                    SELECT *, date_trunc(CASE WHEN daily THEN 'day' ELSE 'month' END,
                        at_time AT TIME ZONE 'Europe/Moscow') AS period_start FROM caps
                )
                SELECT pool_id, key, amount, to_char(period_start, CASE WHEN daily THEN 'YYYY-MM-DD' ELSE 'YYYY-MM' END),
                    period_start AT TIME ZONE 'Europe/Moscow',
                    (period_start + CASE WHEN daily THEN interval '1 day' ELSE interval '1 month' END) AT TIME ZONE 'Europe/Moscow'
                FROM periods
            $$;
            REVOKE EXECUTE ON FUNCTION commerce.trf_delegated_caps(uuid,uuid,bigint,timestamptz) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION commerce.trf_delegated_caps(uuid,uuid,bigint,timestamptz) TO commerce_runtime;

            CREATE OR REPLACE FUNCTION commerce.trf_delegated_limits() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                cap record;
                window_id uuid;
            BEGIN
                -- Releases, settlements and corrections belong to the original reservation window.
                FOR cap IN
                    SELECT c.* FROM commerce.trf_reservation_parts p
                    JOIN commerce.trf_reservations r ON (r.space_id,r.id) = (p.space_id,p.reservation_id)
                    JOIN commerce.trf_decision_snapshots s ON (s.space_id,s.id) = (r.space_id,r.snapshot_id)
                    CROSS JOIN LATERAL commerce.trf_delegated_caps(
                        s.space_id, (s.body->>'binding_id')::uuid, s.known_seq, s.effective_at
                    ) c
                    WHERE p.space_id=NEW.space_id AND p.id=NEW.reservation_part_id
                    ORDER BY c.key
                LOOP
                    INSERT INTO commerce.trf_binding_windows AS w
                        (space_id,id,pool_id,sublimit_key,period_key,starts_at,ends_at,calendar_version,limit_minor)
                    VALUES (NEW.space_id,gen_random_uuid(),cap.pool_id,cap.key,
                        cap.period_key,
                        cap.starts_at, cap.ends_at,'1',cap.amount)
                    ON CONFLICT (space_id,pool_id,sublimit_key,period_key) DO NOTHING;
                    UPDATE commerce.trf_binding_windows SET held=held+NEW.delta_held, used=used+NEW.delta_used,
                        limit_minor=CASE WHEN NEW.kind='reserve' THEN cap.amount ELSE limit_minor END
                    WHERE space_id=NEW.space_id AND pool_id=cap.pool_id AND sublimit_key=cap.key
                        AND starts_at=cap.starts_at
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
            CREATE OR REPLACE TRIGGER trf_delegated_limits AFTER INSERT ON commerce.trf_movements
                FOR EACH ROW WHEN (NEW.reservation_part_id IS NOT NULL AND (NEW.delta_held<>0 OR NEW.delta_used<>0))
                EXECUTE FUNCTION commerce.trf_delegated_limits();
            SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        $db = DB::connection();
        $run = getenv('TEST_RUN_ID');
        if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || ! is_string($run)
            || ! preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $run)
            || ! $db->scalar(<<<'SQL'
                SELECT EXISTS (SELECT FROM pg_catalog.pg_database WHERE datname=current_database()
                    AND datname=? AND pg_catalog.shobj_description(oid, 'pg_database')=?
                    AND current_schema()='commerce' AND session_user IN ('commerce_maintenance', 'commerce_migrator'))
                SQL, ['edufy_clean_'.$run, 'edufy-test-run:'.$run])) {
            throw new LogicException('Delegated limit teardown requires the run-owned commerce clean-install database.');
        }

        $db->unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trf_delegated_limits ON commerce.trf_movements;
            DROP FUNCTION IF EXISTS commerce.trf_delegated_limits();
            DROP FUNCTION IF EXISTS commerce.trf_delegated_caps(uuid,uuid,bigint,timestamptz);
            SQL);
    }

    private function connectionForMigration(): Connection
    {
        OwnerAdmission::require('commerce.migrations.execute');
        $db = DB::connection();
        if ($db->scalar('SELECT current_schema()') !== 'commerce' || ! OwnerAdmission::installationLogin($db)) {
            throw new LogicException('Delegated limits require the commerce migrator connection.');
        }

        return $db;
    }
};

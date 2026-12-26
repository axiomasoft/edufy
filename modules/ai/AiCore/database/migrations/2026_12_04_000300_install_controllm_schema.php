<?php

declare(strict_types=1);

use AiCore\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        $schema = config('aicore.controllm.schema', 'ai');
        if (config('packman.schema.auto_load_migrations') !== false || $schema !== 'ai'
            || DB::scalar('SELECT current_schema()') !== 'ai' || ! $this->installationLogin()) {
            throw new LogicException('ControLlm requires the AiCore migrator and host-managed migrations.');
        }
        foreach (app('migrator')->paths() as $path) {
            if (preg_match('~/(?:vendor/axiomasoft/|\.private/)controllm~i', $path)) {
                throw new LogicException('Unexpected ControLlm package migration path.');
            }
        }
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION cllm_reject_immutable_mutation() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'ControLLM immutable record cannot be updated or deleted';
END;
$$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION cllm_metering_records_enforce_transitions() RETURNS trigger AS $$
BEGIN
    IF OLD.state = NEW.state THEN
        RETURN NEW;
    END IF;
    IF OLD.state IN ('released', 'platform_absorbed', 'reserve_denied') THEN
        RAISE EXCEPTION 'Invalid ControLLM terminal transition from % to %', OLD.state, NEW.state;
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TABLE IF NOT EXISTS cllm_rate_cards (
    id              UUID PRIMARY KEY,
    slug            TEXT NOT NULL,
    version         INTEGER NOT NULL,
    digest          TEXT NOT NULL UNIQUE,
    issuer          TEXT NOT NULL,
    key_id          TEXT NOT NULL,
    currency        TEXT NOT NULL,
    valid_from      TIMESTAMPTZ NOT NULL,
    valid_until     TIMESTAMPTZ NOT NULL,
    entries_json    JSONB NOT NULL,
    signed_envelope JSONB NOT NULL,
    published_by    TEXT,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TRIGGER cllm_rate_cards_immutable
    BEFORE UPDATE OR DELETE ON cllm_rate_cards
    FOR EACH ROW EXECUTE FUNCTION cllm_reject_immutable_mutation();

CREATE TABLE IF NOT EXISTS cllm_credit_policies (
    id              UUID PRIMARY KEY,
    digest          TEXT NOT NULL UNIQUE,
    version         INTEGER NOT NULL,
    conversion_mode TEXT NOT NULL,
    credit_scale    INTEGER NOT NULL,
    policy_json     JSONB NOT NULL,
    published_by    TEXT,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TRIGGER cllm_credit_policies_immutable
    BEFORE UPDATE OR DELETE ON cllm_credit_policies
    FOR EACH ROW EXECUTE FUNCTION cllm_reject_immutable_mutation();

CREATE TABLE IF NOT EXISTS cllm_policy_accounts (
    account_key     TEXT PRIMARY KEY,
    scope_kind      TEXT NOT NULL,
    dimension_key   TEXT NOT NULL,
    unit_kind       TEXT NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS cllm_metering_records (
    call_id                         UUID PRIMARY KEY,
    physical_call_id                UUID,
    logical_request_id              TEXT NOT NULL,
    attempt_no                      INTEGER NOT NULL DEFAULT 1,
    external_reserve_key            TEXT,
    external_reservation_ref        TEXT,
    tenant_ref                      TEXT NOT NULL,
    provider                        TEXT NOT NULL,
    model                           TEXT NOT NULL,
    billing_mode                    TEXT NOT NULL DEFAULT 'metered_api',
    provider_currency               TEXT NOT NULL DEFAULT 'USD',
    credit_scale                    INTEGER NOT NULL DEFAULT 4,
    rate_card_digest                TEXT,
    credit_policy_digest            TEXT,
    state                           TEXT NOT NULL,
    dispatch_key                    TEXT,
    dispatch_fence                  BIGINT,
    state_version                   BIGINT,
    fact_id                         TEXT,
    usage_revision                  INTEGER,
    usage_revision_digest           TEXT,
    reserved_credits_minor          BIGINT NOT NULL DEFAULT 0,
    settled_credits_minor           BIGINT,
    overdraft_credits_minor         BIGINT NOT NULL DEFAULT 0,
    refunded_credits_minor          BIGINT NOT NULL DEFAULT 0,
    absorbed_credits_minor          BIGINT NOT NULL DEFAULT 0,
    confirmed_provider_cost_amount  NUMERIC(20, 6),
    pinned_receipt_sha256           TEXT,
    attribution_json                JSONB,
    bounds_json                     JSONB,
    created_at                      TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at                      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TRIGGER trg_cllm_metering_records_enforce_transitions
    BEFORE UPDATE ON cllm_metering_records
    FOR EACH ROW EXECUTE FUNCTION cllm_metering_records_enforce_transitions();

CREATE TABLE IF NOT EXISTS cllm_external_effect_intents (
    id              UUID PRIMARY KEY,
    call_id         UUID NOT NULL,
    effect_kind     TEXT NOT NULL,
    effect_key      TEXT NOT NULL UNIQUE,
    state           TEXT NOT NULL,
    payload_json    JSONB,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS cllm_reconciliation_events (
    id              UUID PRIMARY KEY,
    call_id         UUID NOT NULL,
    event_type      TEXT NOT NULL,
    actor_ref       TEXT,
    note            TEXT,
    receipt_sha256  TEXT,
    payload_json    JSONB,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TRIGGER cllm_reconciliation_events_immutable
    BEFORE UPDATE OR DELETE ON cllm_reconciliation_events
    FOR EACH ROW EXECUTE FUNCTION cllm_reject_immutable_mutation();
SQL);
        DB::statement('ALTER TABLE ai.ai_run_executions ADD COLUMN attempt_dispatched boolean NOT NULL DEFAULT false,
            ADD COLUMN provider_reservation_id uuid UNIQUE, ADD COLUMN provider_attempt text, ADD COLUMN physical_call_id uuid,
            ADD COLUMN dispatch_request jsonb, ADD COLUMN dispatch_fence bigint, ADD COLUMN dispatch_state_version bigint, ADD COLUMN provider_receipt jsonb');
        DB::statement("ALTER TABLE ai.cllm_rate_cards ADD COLUMN wire_envelope jsonb DEFAULT nullif(current_setting('edufy.rate_card_envelope', true), '')::jsonb");
        DB::statement('ALTER TABLE ai.cllm_metering_records ADD COLUMN voice_dispatch_request jsonb,
            ADD COLUMN voice_dispatched boolean NOT NULL DEFAULT false, ADD COLUMN voice_session_ref text UNIQUE, ADD COLUMN voice_receipt jsonb');
        DB::statement('ALTER TABLE ai.ai_run_intents ADD COLUMN controllm_plan jsonb');
    }

    public function down(): void
    {
        $error = 'ControLLM teardown requires the current run-owned disposable clean-install database.';
        try {
            OwnerAdmission::require('ai.migrations.execute');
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
            || $db->scalar('SELECT current_schema()') !== 'ai') {
            throw new LogicException($error);
        }

        if (config('aicore.controllm.schema', 'ai') !== 'ai'
            || ! in_array($db->scalar('SELECT session_user'), ['ai_migrator', 'ai_maintenance'], true)) {
            throw new LogicException($error);
        }
        DB::statement('ALTER TABLE ai.ai_run_intents DROP COLUMN controllm_plan');
        DB::statement('ALTER TABLE ai.ai_run_executions DROP COLUMN attempt_dispatched, DROP COLUMN provider_reservation_id,
            DROP COLUMN provider_attempt, DROP COLUMN physical_call_id, DROP COLUMN dispatch_request, DROP COLUMN dispatch_fence, DROP COLUMN dispatch_state_version,
            DROP COLUMN provider_receipt');
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS cllm_reconciliation_events;
DROP TABLE IF EXISTS cllm_external_effect_intents;
DROP TABLE IF EXISTS cllm_metering_records;
DROP TABLE IF EXISTS cllm_policy_accounts;
DROP TABLE IF EXISTS cllm_credit_policies;
DROP TABLE IF EXISTS cllm_rate_cards;
DROP FUNCTION IF EXISTS cllm_metering_records_enforce_transitions();
DROP FUNCTION IF EXISTS cllm_reject_immutable_mutation();
SQL);
    }

    private function installationLogin(): bool
    {
        if (DB::scalar('SELECT session_user') === 'ai_migrator') {
            return true;
        }

        // RefreshDatabase migrates as the owner of the guarded module-suite database.
        $run = getenv('TEST_RUN_ID');

        return app()->environment('testing') && getenv('EDUFY_TEST_DATABASE') === 'guarded'
            && is_string($run) && preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $run)
            && DB::scalar(<<<'SQL'
                SELECT EXISTS (SELECT FROM pg_catalog.pg_database WHERE datname = current_database()
                    AND datname = ? AND pg_catalog.pg_get_userbyid(datdba) = session_user
                    AND pg_catalog.shobj_description(oid, 'pg_database') = ?)
                SQL, ['edufy_'.$run.'_test', 'edufy-test-run:'.$run]);
    }
};

-- Эталон DDL PostgreSQL 19 для самостоятельного пакета ControLLM (P2.3, Canonical v6.0: A3 #1, #2, #13, #23; A4 #1, #3, #4, #21; A5 #1–#5).
-- Файл: /home/vostrikov/projects/packages/controllm/packages/core/database/migrations/2026_11_29_000001_create_controllm_tables.php
-- Требует расширение btree_gist (в Edufy установлено в public; используется для запрета пересечения интервалов rate-карт).
--
-- ГАРАНТИИ ПРОТОКОЛА P2.3 (1:1 соответствие):
-- 1. Точные 15 состояний cllm_metering_records.state:
--      reserve_pending, reserve_denied, reserved, dispatching, settle_pending, overdraft_pending,
--      release_pending, refund_pending, settled, settled_conservative, reconciled_overdraft,
--      unknown, abandoned_unknown, platform_absorbed, released.
-- 2. Единая таблица row-lock UnknownPolicyGuard: cllm_policy_accounts (account_key VARCHAR(191) PRIMARY KEY).
-- 3. Раздельные долговечные ключи КАЖДОГО внешнего эффекта:
--      external_reserve_key, external_dispatch_key, external_capture_key,
--      external_overdraft_key, external_release_key, external_refund_key
--    + колонки ревизии факта (external_fact_id, external_usage_revision, external_usage_revision_digest)
--      для консервативного capture_v2 -> позднего refund_v2 (Tariffler CorrectUsage::prepareCorrection()/executePreparedCorrection(), A4 #1, A5 #1)
--    + журнал cllm_external_effect_intents(effect_kind IN ('reserve','dispatch','capture','overdraft','release','refund')).
-- 4. ВСЕ кредитные суммы (до 10^28) хранятся строго в pending_credits_minor NUMERIC(38,0)
--    (НИКОГДА в pending_amount_numeric NUMERIC(30,8), который опционален только для USD-свидетельства провайдера!).
-- 5. В КАЖДОМ терминальном CHECK-ограничении указаны явные IS NOT NULL предикаты для КАЖДОГО операнда
--    (защита от трёхзначной логики PostgreSQL UNKNOWN, A3 #23):
--    - settled и reconciled_overdraft строго требуют reconciled_at IS NOT NULL (A5 #3);
--    - platform_absorbed строго требует settled=0, overdraft=0, refunded=0, absorbed=reserved>0, reconciled_at IS NOT NULL, evidence_sha256 IS NOT NULL (A4 #21).
-- 6. Триггер BEFORE UPDATE cllm_metering_records_enforce_transitions() жёстко обеспечивает матрицу переходов на уровне SQL (A5 #4, A5 #5):
--    - терминальные состояния (settled, reconciled_overdraft, platform_absorbed, released, reserve_denied) ИММУТАБЕЛЬНЫ;
--    - platform_absorbed допустим СТРОГО из unknown | abandoned_unknown (reconciled_overdraft -> platform_absorbed отклоняется SQL!);
--    - прямой переход settled_conservative -> settled допустим СТРОГО при нулевом денежном эффекте (actual = reserved, refunded = 0, overdraft = 0, с evidence_sha256, pinned_receipt_sha256 и reconciled_at, 0 вызовов Commerce!).
-- 7. Единое каноническое событие сверки квитанции: 'receipt_reconciliation'.

CREATE TABLE cllm_rate_cards (
    id              UUID PRIMARY KEY,
    slug            VARCHAR(120) NOT NULL,
    version         INTEGER NOT NULL CHECK (version >= 1),
    digest          CHAR(64) NOT NULL UNIQUE CHECK (digest ~ '^[a-f0-9]{64}$'),
    issuer_id       VARCHAR(120) NOT NULL,
    issuer_key_id   VARCHAR(120) NOT NULL,
    signature       TEXT NOT NULL CHECK (length(signature) > 0),
    currency        CHAR(3) NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
    valid_from      TIMESTAMPTZ NOT NULL,
    valid_until     TIMESTAMPTZ NOT NULL,
    entries_json    JSONB NOT NULL,
    created_by      VARCHAR(128) NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (slug, version),
    CHECK (valid_until > valid_from),
    CONSTRAINT cllm_rate_cards_no_overlap_excl
        EXCLUDE USING gist (slug WITH =, tstzrange(valid_from, valid_until, '[)') WITH &&)
);

CREATE TABLE cllm_credit_policies (
    id              UUID PRIMARY KEY,
    slug            VARCHAR(120) NOT NULL,
    version         INTEGER NOT NULL CHECK (version >= 1),
    digest          CHAR(64) NOT NULL UNIQUE CHECK (digest ~ '^[a-f0-9]{64}$'),
    issuer_id       VARCHAR(120) NOT NULL,
    issuer_key_id   VARCHAR(120) NOT NULL,
    signature       TEXT NOT NULL CHECK (length(signature) > 0),
    conversion_mode VARCHAR(32) NOT NULL CHECK (conversion_mode IN (
        'reference_model_anchor', 'cost_multiplier', 'explicit_per_model_weights'
    )),
    credit_scale    SMALLINT NOT NULL CHECK (credit_scale BETWEEN 0 AND 6),
    policy_json     JSONB NOT NULL,
    valid_from      TIMESTAMPTZ NOT NULL,
    valid_until     TIMESTAMPTZ NOT NULL,
    created_by      VARCHAR(128) NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (slug, version),
    CHECK (valid_until > valid_from),
    CONSTRAINT cllm_credit_policies_no_overlap_excl
        EXCLUDE USING gist (slug WITH =, tstzrange(valid_from, valid_until, '[)') WITH &&)
);

CREATE OR REPLACE FUNCTION cllm_reject_immutable_mutation() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'ControLLM immutable table % cannot be modified or deleted', TG_TABLE_NAME;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER cllm_rate_cards_immutable
    BEFORE UPDATE OR DELETE ON cllm_rate_cards
    FOR EACH ROW EXECUTE FUNCTION cllm_reject_immutable_mutation();

CREATE TRIGGER cllm_credit_policies_immutable
    BEFORE UPDATE OR DELETE ON cllm_credit_policies
    FOR EACH ROW EXECUTE FUNCTION cllm_reject_immutable_mutation();

-- Единая таблица row-lock и лимитов экспозиции для race-free UnknownPolicyGuard (SELECT ... FOR UPDATE, A3 #1):
-- - Agelto policy: account_key = 'account:' || <account_id> || ':' || <currency>, scope_kind='account', dimension_key=<currency>, unit_kind='currency_micros'
-- - Edufy policy:  account_key = 'tenant:'  || <tenant_ref> || ':scale:' || <credit_scale>, scope_kind='tenant', dimension_key='scale:<credit_scale>', unit_kind='credit_minor'
CREATE TABLE cllm_policy_accounts (
    account_key              VARCHAR(191) PRIMARY KEY,
    scope_kind               VARCHAR(32) NOT NULL CHECK (scope_kind IN ('tenant', 'account')),
    dimension_key            VARCHAR(32) NOT NULL,
    unit_kind                VARCHAR(20) NOT NULL CHECK (unit_kind IN ('credit_minor', 'currency_micros')),
    unknown_count_threshold  INTEGER NOT NULL DEFAULT 3 CHECK (unknown_count_threshold >= 1),
    hard_exposure_cap        NUMERIC(38,0) NULL CHECK (hard_exposure_cap IS NULL OR hard_exposure_cap >= 0),
    updated_at               TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()
);

-- Durable intent-first леджер вызовов ИИ (15 состояний, 1:1 с протоколом P2.3 и Spec 03):
--   reserve_pending -> reserve_denied (дефинитивный отказ до удержания; external_reserve_key IS NULL AND external_release_key IS NULL)
--   reserve_pending -> reserved -> dispatching -> settle_pending -> settled (settled_at NOT NULL AND reconciled_at NOT NULL!)
--   dispatching -> settle_pending -> overdraft_pending -> reconciled_overdraft (settled_at NOT NULL AND reconciled_at NOT NULL!)
--   reserved -> release_pending -> released (НИКОГДА напрямую reserved -> released и НИКОГДА после dispatching!)
--   dispatching | unknown -> settle_pending -> settled_conservative:
--     - actual < reserved:   settled_conservative -> refund_pending -> settled (поздний возврат разницы через commerce.reservations.refund_v2!)
--     - actual = reserved:   settled_conservative -> settled (атомарная привязка VerifiedReceipt с 0 вторых вызовов Commerce, A5 #5!)
--     - actual > reserved:   settled_conservative -> overdraft_pending -> reconciled_overdraft (досписание избытка через commerce.reservations.record_overdraft_v2!)
--   dispatching -> unknown -> abandoned_unknown | settle_pending | platform_absorbed
--   abandoned_unknown -> platform_absorbed (НИКОГДА из reconciled_overdraft или любого терминального состояния, A5 #4!)
CREATE TABLE cllm_metering_records (
    call_id                         UUID PRIMARY KEY,
    physical_call_id                UUID NOT NULL UNIQUE,
    logical_request_id              UUID NOT NULL,
    request_epoch                   INTEGER NOT NULL DEFAULT 1 CHECK (request_epoch >= 1),
    operation_id                    UUID NOT NULL UNIQUE,
    request_fingerprint             CHAR(64) NOT NULL CHECK (request_fingerprint ~ '^[a-f0-9]{64}$'),
    tenant_ref                      VARCHAR(128) NOT NULL,
    account_id                      VARCHAR(128) NULL,
    -- Раздельные идемпотентные ключи КАЖДОГО внешнего эффекта (сохраняются ДО сетевого I/O; NULL для reserve_denied!)
    external_reserve_key            VARCHAR(191) NULL UNIQUE,
    external_dispatch_key           VARCHAR(191) NULL UNIQUE,
    external_capture_key            VARCHAR(191) NULL UNIQUE,
    external_overdraft_key          VARCHAR(191) NULL UNIQUE,
    external_release_key            VARCHAR(191) NULL UNIQUE,
    external_refund_key             VARCHAR(191) NULL UNIQUE,
    -- Долговечная фиксация параметров текущего pending-перехода ДО внешнего I/O:
    -- ВСЕ кредитные суммы (до 10^28) — строго в pending_credits_minor NUMERIC(38,0);
    -- pending_amount_numeric NUMERIC(30,8) — строго опционально только для USD-свидетельства провайдера!
    pending_request_digest          CHAR(64) NULL CHECK (pending_request_digest IS NULL OR pending_request_digest ~ '^[a-f0-9]{64}$'),
    pending_evidence_sha256         CHAR(64) NULL CHECK (pending_evidence_sha256 IS NULL OR pending_evidence_sha256 ~ '^[a-f0-9]{64}$'),
    pending_credits_minor           NUMERIC(38,0) NULL CHECK (pending_credits_minor IS NULL OR (pending_credits_minor >= 0 AND pending_credits_minor <= 10000000000000000000000000000)),
    pending_amount_numeric          NUMERIC(30,8) NULL CHECK (pending_amount_numeric IS NULL OR pending_amount_numeric >= 0),
    -- Состояние внешнего владельца резерва и ревизия факта Tariffler/Commerce (для capture_v2 conservative -> refund_v2, A4 #1)
    external_reservation_ref        VARCHAR(128) NULL,
    external_state_version          BIGINT NULL CHECK (external_state_version IS NULL OR external_state_version >= 1),
    external_fact_id                TEXT NULL,
    external_usage_revision         INTEGER NULL CHECK (external_usage_revision IS NULL OR external_usage_revision >= 1),
    external_usage_revision_digest  CHAR(64) NULL CHECK (external_usage_revision_digest IS NULL OR external_usage_revision_digest ~ '^[0-9a-f]{64}$'),
    dispatch_fence                  BIGINT NULL CHECK (dispatch_fence IS NULL OR dispatch_fence >= 1),
    attempt_no                      INTEGER NOT NULL DEFAULT 1 CHECK (attempt_no >= 1),
    provider                        VARCHAR(64) NOT NULL,
    model                           VARCHAR(128) NOT NULL,
    billing_mode                    VARCHAR(32) NOT NULL CHECK (billing_mode IN ('metered_api', 'subscription_quota', 'byok')),
    rate_card_digest                CHAR(64) NOT NULL REFERENCES cllm_rate_cards(digest) ON DELETE RESTRICT,
    credit_policy_digest            CHAR(64) NOT NULL REFERENCES cllm_credit_policies(digest) ON DELETE RESTRICT,
    provider_currency               CHAR(3) NOT NULL CHECK (provider_currency ~ '^[A-Z]{3}$'),
    credit_scale                    SMALLINT NOT NULL CHECK (credit_scale BETWEEN 0 AND 6),
    attribution                     JSONB NOT NULL DEFAULT '{}'::jsonb,
    -- Pre-flight верхние границы: <= 10^15 micros (10^9 currency units) и <= 10^28 credits minor
    upper_bound_cost_amount         NUMERIC(30,8) NOT NULL CHECK (upper_bound_cost_amount >= 0 AND upper_bound_cost_amount <= 1000000000.00000000),
    reserved_credits_minor          NUMERIC(38,0) NOT NULL CHECK (reserved_credits_minor >= 0 AND reserved_credits_minor <= 10000000000000000000000000000),
    estimated_provider_cost_amount  NUMERIC(30,8) NULL CHECK (estimated_provider_cost_amount IS NULL OR estimated_provider_cost_amount >= 0),
    confirmed_provider_cost_amount  NUMERIC(30,8) NULL CHECK (confirmed_provider_cost_amount IS NULL OR confirmed_provider_cost_amount >= 0),
    actual_credits_minor            NUMERIC(38,0) NULL CHECK (actual_credits_minor IS NULL OR actual_credits_minor >= 0),
    settled_credits_minor           NUMERIC(38,0) NULL CHECK (settled_credits_minor IS NULL OR settled_credits_minor >= 0),
    overdraft_credits_minor         NUMERIC(38,0) NOT NULL DEFAULT 0 CHECK (overdraft_credits_minor >= 0),
    refunded_credits_minor          NUMERIC(38,0) NOT NULL DEFAULT 0 CHECK (refunded_credits_minor >= 0),
    absorbed_credits_minor          NUMERIC(38,0) NOT NULL DEFAULT 0 CHECK (absorbed_credits_minor >= 0),
    usage_confirmed                 BOOLEAN NOT NULL DEFAULT FALSE,
    reconciliation_required         BOOLEAN NOT NULL DEFAULT FALSE,
    usage_json                      JSONB NULL,
    -- Закреплённый SHA-256 конверта ReceiptStore (проверяется при каждом ReceiptStore::inspect())
    pinned_receipt_sha256           CHAR(64) NULL CHECK (pinned_receipt_sha256 IS NULL OR pinned_receipt_sha256 ~ '^[a-f0-9]{64}$'),
    evidence_sha256                 CHAR(64) NULL CHECK (evidence_sha256 IS NULL OR evidence_sha256 ~ '^[a-f0-9]{64}$'),
    usage_digest                    CHAR(64) NULL CHECK (usage_digest IS NULL OR usage_digest ~ '^[a-f0-9]{64}$'),
    state                           VARCHAR(32) NOT NULL CHECK (state IN (
        'reserve_pending',
        'reserve_denied',
        'reserved',
        'dispatching',
        'settle_pending',
        'overdraft_pending',
        'release_pending',
        'refund_pending',
        'settled',
        'settled_conservative',
        'reconciled_overdraft',
        'unknown',
        'abandoned_unknown',
        'platform_absorbed',
        'released'
    )),
    lease_expires_at                TIMESTAMPTZ NULL,
    dispatched_at                   TIMESTAMPTZ NULL,
    settled_at                      TIMESTAMPTZ NULL,
    reconciled_at                   TIMESTAMPTZ NULL,
    created_at                      TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    updated_at                      TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    -- Инварианты pending-переходов (каждый кредитный внешний эффект фиксирует свой ключ и pending_credits_minor NUMERIC(38,0) ДО I/O!)
    CHECK (state <> 'reserve_pending' OR (
        external_reserve_key IS NOT NULL
        AND pending_request_digest IS NOT NULL
        AND pending_credits_minor IS NOT NULL
    )),
    CHECK (state <> 'settle_pending' OR (
        external_reserve_key IS NOT NULL
        AND external_capture_key IS NOT NULL
        AND pending_request_digest IS NOT NULL
        AND pending_credits_minor IS NOT NULL
    )),
    CHECK (state <> 'overdraft_pending' OR (
        external_reserve_key IS NOT NULL
        AND external_capture_key IS NOT NULL
        AND external_overdraft_key IS NOT NULL
        AND pending_request_digest IS NOT NULL
        AND pending_evidence_sha256 IS NOT NULL
        AND pending_credits_minor IS NOT NULL
    )),
    CHECK (state <> 'release_pending' OR (
        external_reserve_key IS NOT NULL
        AND external_release_key IS NOT NULL
        AND pending_request_digest IS NOT NULL
        AND dispatched_at IS NULL
    )),
    -- Поздний возврат разницы (settled_conservative -> refund_pending -> settled, A3 #2 + #23)
    CHECK (state <> 'refund_pending' OR (
        external_refund_key IS NOT NULL
        AND actual_credits_minor IS NOT NULL
        AND settled_credits_minor IS NOT NULL
        AND pending_request_digest IS NOT NULL
        AND pending_evidence_sha256 IS NOT NULL
        AND pending_credits_minor IS NOT NULL
        AND actual_credits_minor < settled_credits_minor
        AND pending_credits_minor = settled_credits_minor - actual_credits_minor
    )),
    -- Состояния после успешного резерва обязаны иметь external_reserve_key и external_reservation_ref
    CHECK (state NOT IN (
        'reserved', 'dispatching', 'settle_pending', 'overdraft_pending', 'release_pending',
        'refund_pending', 'settled', 'settled_conservative', 'reconciled_overdraft',
        'unknown', 'abandoned_unknown'
    ) OR (external_reserve_key IS NOT NULL AND external_reservation_ref IS NOT NULL)),
    -- Состояния после dispatch обязаны иметь external_dispatch_key, dispatch_fence и dispatched_at
    CHECK (state NOT IN (
        'dispatching', 'settle_pending', 'overdraft_pending', 'refund_pending',
        'settled', 'settled_conservative', 'reconciled_overdraft', 'unknown', 'abandoned_unknown'
    ) OR (external_dispatch_key IS NOT NULL AND dispatch_fence IS NOT NULL AND dispatched_at IS NOT NULL)),
    -- Терминальные и расчётные инварианты с явными IS NOT NULL предикатами для КАЖДОГО операнда (A3 #1, #2, #23; A5 #3):
    CHECK (state <> 'settled' OR (
        actual_credits_minor IS NOT NULL
        AND settled_credits_minor IS NOT NULL
        AND overdraft_credits_minor IS NOT NULL
        AND refunded_credits_minor IS NOT NULL
        AND settled_at IS NOT NULL
        AND reconciled_at IS NOT NULL
        AND settled_credits_minor = actual_credits_minor
        AND overdraft_credits_minor = 0
    )),
    CHECK (state <> 'settled_conservative' OR (
        settled_credits_minor IS NOT NULL
        AND reserved_credits_minor IS NOT NULL
        AND overdraft_credits_minor IS NOT NULL
        AND settled_at IS NOT NULL
        AND settled_credits_minor = reserved_credits_minor
        AND overdraft_credits_minor = 0
    )),
    CHECK (state <> 'reconciled_overdraft' OR (
        actual_credits_minor IS NOT NULL
        AND settled_credits_minor IS NOT NULL
        AND overdraft_credits_minor IS NOT NULL
        AND reserved_credits_minor IS NOT NULL
        AND external_overdraft_key IS NOT NULL
        AND evidence_sha256 IS NOT NULL
        AND settled_at IS NOT NULL
        AND reconciled_at IS NOT NULL
        AND actual_credits_minor > reserved_credits_minor
        AND settled_credits_minor = actual_credits_minor
        AND overdraft_credits_minor = actual_credits_minor - reserved_credits_minor
    )),
    -- Release разрешён строго ДО dispatch (S10) и требует наличие обоих external_reserve_key и external_release_key (A3 #1, #23)
    CHECK (state <> 'released' OR (
        external_reserve_key IS NOT NULL
        AND external_release_key IS NOT NULL
        AND dispatched_at IS NULL
        AND settled_credits_minor IS NOT NULL
        AND overdraft_credits_minor IS NOT NULL
        AND settled_credits_minor = 0
        AND overdraft_credits_minor = 0
    )),
    -- Дефинитивный отказ резерва (до удержания у владельца квот): оба ключа строго NULL (A3 #1, #23)
    CHECK (state <> 'reserve_denied' OR (
        external_reserve_key IS NULL
        AND external_release_key IS NULL
        AND external_reservation_ref IS NULL
        AND dispatched_at IS NULL
        AND settled_credits_minor IS NOT NULL
        AND overdraft_credits_minor IS NOT NULL
        AND settled_credits_minor = 0
        AND overdraft_credits_minor = 0
    )),
    -- Поглощение платформой (разрешено СТРОГО из unknown | abandoned_unknown, НИКОГДА из reconciled_overdraft, A4 #21!):
    CHECK (state <> 'platform_absorbed' OR (
        settled_credits_minor IS NOT NULL
        AND overdraft_credits_minor IS NOT NULL
        AND refunded_credits_minor IS NOT NULL
        AND absorbed_credits_minor IS NOT NULL
        AND reserved_credits_minor IS NOT NULL
        AND settled_credits_minor = 0
        AND overdraft_credits_minor = 0
        AND refunded_credits_minor = 0
        AND absorbed_credits_minor = reserved_credits_minor
        AND absorbed_credits_minor > 0
        AND reconciled_at IS NOT NULL
        AND evidence_sha256 IS NOT NULL
    )),
    CHECK (usage_json IS NULL OR usage_digest IS NOT NULL),
    CHECK (pinned_receipt_sha256 IS NULL OR evidence_sha256 IS NULL OR pinned_receipt_sha256 = evidence_sha256)
);

CREATE INDEX cllm_metering_tenant_state_scale_idx
    ON cllm_metering_records (tenant_ref, credit_scale, state, logical_request_id);
CREATE INDEX cllm_metering_account_currency_state_idx
    ON cllm_metering_records (account_id, provider_currency, state, logical_request_id)
    WHERE account_id IS NOT NULL;
CREATE INDEX cllm_metering_pending_recovery_idx
    ON cllm_metering_records (state, updated_at ASC)
    WHERE state IN ('reserve_pending', 'settle_pending', 'overdraft_pending', 'release_pending', 'refund_pending');
CREATE INDEX cllm_metering_attribution_gin
    ON cllm_metering_records USING GIN (attribution);
CREATE INDEX cllm_metering_analytics_currency_idx
    ON cllm_metering_records (provider_currency, credit_scale, provider, model, created_at DESC);

-- SQL-принуждение точной матрицы переходов состояний cllm_metering_records (A5 #4, A5 #5):
-- 1. Терминальные состояния ('settled', 'reconciled_overdraft', 'platform_absorbed', 'released', 'reserve_denied') строго ИММУТАБЕЛЬНЫ.
-- 2. 'platform_absorbed' разрешён СТРОГО при OLD.state IN ('unknown', 'abandoned_unknown') (прямой SQL UPDATE из reconciled_overdraft отклоняется!).
-- 3. Прямой переход settled_conservative -> settled разрешён СТРОГО при нулевом денежном эффекте (actual = reserved, refunded = 0, overdraft = 0,
--    с прикреплёнными evidence_sha256, pinned_receipt_sha256 и reconciled_at, 0 дополнительных вызовов Commerce!).
CREATE OR REPLACE FUNCTION cllm_metering_records_enforce_transitions() RETURNS trigger AS $$
BEGIN
    IF OLD.state IN ('settled', 'reconciled_overdraft', 'platform_absorbed', 'released', 'reserve_denied') THEN
        RAISE EXCEPTION 'ControLLM terminal metering state % is immutable (attempted transition to %)', OLD.state, NEW.state;
    END IF;

    IF NEW.state = OLD.state THEN
        RETURN NEW;
    END IF;

    IF (OLD.state = 'reserve_pending'      AND NEW.state IN ('reserved', 'reserve_denied'))
    OR (OLD.state = 'reserved'             AND NEW.state IN ('dispatching', 'release_pending'))
    OR (OLD.state = 'dispatching'          AND NEW.state IN ('settle_pending', 'unknown'))
    OR (OLD.state = 'settle_pending'       AND NEW.state IN ('settled', 'settled_conservative', 'overdraft_pending'))
    OR (OLD.state = 'overdraft_pending'    AND NEW.state = 'reconciled_overdraft')
    OR (OLD.state = 'release_pending'      AND NEW.state = 'released')
    OR (OLD.state = 'refund_pending'       AND NEW.state = 'settled')
    OR (OLD.state = 'settled_conservative' AND NEW.state IN ('refund_pending', 'overdraft_pending'))
    OR (OLD.state = 'settled_conservative' AND NEW.state = 'settled'
        AND NEW.actual_credits_minor IS NOT NULL
        AND NEW.actual_credits_minor = OLD.reserved_credits_minor
        AND NEW.settled_credits_minor = OLD.reserved_credits_minor
        AND NEW.refunded_credits_minor = 0
        AND NEW.overdraft_credits_minor = 0
        AND NEW.evidence_sha256 IS NOT NULL
        AND NEW.pinned_receipt_sha256 IS NOT NULL
        AND NEW.reconciled_at IS NOT NULL)
    OR (OLD.state = 'unknown'              AND NEW.state IN ('abandoned_unknown', 'settle_pending', 'platform_absorbed'))
    OR (OLD.state = 'abandoned_unknown'    AND NEW.state = 'platform_absorbed')
    THEN
        RETURN NEW;
    END IF;

    RAISE EXCEPTION 'Illegal ControLLM metering state transition: % -> %', OLD.state, NEW.state;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_cllm_metering_records_enforce_transitions
    BEFORE UPDATE ON cllm_metering_records
    FOR EACH ROW EXECUTE FUNCTION cllm_metering_records_enforce_transitions();

-- Независимый журнал долговечных намерений внешних эффектов: хранит состояние, ключ, digest и сумму
-- отдельно для reserve, dispatch, capture, overdraft, release и refund (A3 #2, #13).
-- Все кредитные суммы (до 10^28) — строго в pending_credits_minor NUMERIC(38,0)!
-- pending_amount_numeric NUMERIC(30,8) — строго опционально для USD-свидетельства провайдера.
CREATE TABLE cllm_external_effect_intents (
    id                      UUID PRIMARY KEY,
    call_id                 UUID NOT NULL REFERENCES cllm_metering_records(call_id) ON DELETE RESTRICT,
    effect_kind             VARCHAR(32) NOT NULL CHECK (effect_kind IN (
        'reserve', 'dispatch', 'capture', 'overdraft', 'release', 'refund'
    )),
    idempotency_key         VARCHAR(191) NOT NULL UNIQUE,
    request_digest          CHAR(64) NOT NULL CHECK (request_digest ~ '^[a-f0-9]{64}$'),
    evidence_digest         CHAR(64) NULL CHECK (evidence_digest IS NULL OR evidence_digest ~ '^[a-f0-9]{64}$'),
    pending_credits_minor   NUMERIC(38,0) NULL CHECK (pending_credits_minor IS NULL OR (pending_credits_minor >= 0 AND pending_credits_minor <= 10000000000000000000000000000)),
    pending_amount_numeric  NUMERIC(30,8) NULL CHECK (pending_amount_numeric IS NULL OR pending_amount_numeric >= 0),
    status                  VARCHAR(16) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'succeeded', 'failed')),
    lookup_result           JSONB NULL,
    created_at              TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    updated_at              TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (call_id, effect_kind),
    CHECK (effect_kind NOT IN ('reserve', 'capture', 'overdraft', 'refund') OR pending_credits_minor IS NOT NULL)
);

CREATE INDEX cllm_external_effect_intents_pending_idx
    ON cllm_external_effect_intents (status, updated_at ASC)
    WHERE status = 'pending';

CREATE TABLE cllm_reconciliation_events (
    id                  UUID PRIMARY KEY,
    call_id             UUID NOT NULL REFERENCES cllm_metering_records(call_id) ON DELETE RESTRICT,
    event_kind          VARCHAR(40) NOT NULL CHECK (event_kind IN (
        'conservative_settlement',
        'receipt_reconciliation',
        'overdraft_recorded',
        'unknown_escalated',
        'abandoned_unknown_marked',
        'platform_absorbed',
        'reconciliation_required'
    )),
    idempotency_key     VARCHAR(191) NOT NULL,
    actor               VARCHAR(128) NOT NULL,
    reason              TEXT NOT NULL,
    evidence_sha256     CHAR(64) NULL CHECK (evidence_sha256 IS NULL OR evidence_sha256 ~ '^[a-f0-9]{64}$'),
    usage_digest        CHAR(64) NULL CHECK (usage_digest IS NULL OR usage_digest ~ '^[a-f0-9]{64}$'),
    details             JSONB NOT NULL,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (call_id, event_kind, idempotency_key)
);

CREATE INDEX cllm_reconciliation_call_idx ON cllm_reconciliation_events (call_id, created_at ASC);

CREATE TRIGGER cllm_reconciliation_events_immutable
    BEFORE UPDATE OR DELETE ON cllm_reconciliation_events
    FOR EACH ROW EXECUTE FUNCTION cllm_reject_immutable_mutation();

-- Edufy AiCore Schema Additions (schema: ai)
-- 1. Persistent LearningHumanHandoff (replaces in-memory $handoffs[] in LearningHumanHandoff.php)
-- 2. Append-only ai_human_handoff_events audit trail
-- 3. Crisis SLA snapshot & escalation deadline (isolated from voluntary handoff & LLM)
-- 4. Paid AI RunPaymentGuard hardening (settlement_basis, pricing_decision, unique publication, leaf funding)
-- Remember (W9 / data-ownership.json): register every new table in architecture/manifests/data-ownership.json!

CREATE TABLE IF NOT EXISTS ai.ai_human_handoffs (
    tenant_scope            TEXT NOT NULL,  -- 'school:<uuid>' or 'private:<owner_uuid>' (NEVER nullable!)
    handoff_key             TEXT NOT NULL,
    session_id              UUID NOT NULL,
    student_id              UUID NOT NULL,
    source_conversation_ref TEXT NOT NULL,
    recipient_id            UUID NOT NULL,
    purpose                 TEXT NOT NULL,
    content_ref             TEXT NOT NULL,  -- opaque pointer to 5-field preview (NO full transcript copy)
    source_revisions_json   JSONB NOT NULL,
    confirmation_digest     TEXT NOT NULL,
    state                   TEXT NOT NULL CHECK (state IN (
                                'prepared', 'pending_dispatch', 'delivery_unknown',
                                'receiver_persisted', 'claimed', 'human_acknowledged',
                                'response_submitted', 'delivered', 'cancelled',
                                'withdrawn', 'withdrawn_after_disclosure'
                            )),
    assignment_version      BIGINT NOT NULL DEFAULT 1 CHECK (assignment_version >= 1),
    claimed_by_teacher_id   UUID,
    claim_token             UUID,
    claim_expires_at        TIMESTAMPTZ,
    sla_snapshot_json       JSONB,
    delivery_outbox_id      UUID,
    receipt_id              TEXT,
    withdrawn_at            TIMESTAMPTZ,
    created_at              TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at              TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (tenant_scope, handoff_key)
);

-- At most one active handoff per (tenant_scope, source_conversation_ref)
CREATE UNIQUE INDEX IF NOT EXISTS uq_ai_handoffs_active_conv
    ON ai.ai_human_handoffs (tenant_scope, source_conversation_ref)
    WHERE state NOT IN ('cancelled', 'withdrawn', 'withdrawn_after_disclosure', 'delivered');

CREATE TABLE IF NOT EXISTS ai.ai_human_handoff_events (
    event_id            UUID PRIMARY KEY,
    tenant_scope        TEXT NOT NULL,
    handoff_key         TEXT NOT NULL,
    from_state          TEXT,
    to_state            TEXT NOT NULL,
    actor_id            TEXT NOT NULL,
    assignment_version  BIGINT NOT NULL,
    claim_token         UUID,
    reason              TEXT,
    occurred_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
    FOREIGN KEY (tenant_scope, handoff_key)
        REFERENCES ai.ai_human_handoffs (tenant_scope, handoff_key) ON DELETE RESTRICT
);

-- Crisis SLA snapshot & single-clock measurement columns (applied via ALTER on existing crisis table)
-- ALTER TABLE ai.ai_crisis_escalations
--   ADD COLUMN IF NOT EXISTS sla_seconds            INTEGER NOT NULL DEFAULT 300 CHECK (sla_seconds > 0),
--   ADD COLUMN IF NOT EXISTS escalation_deadline_at TIMESTAMPTZ NOT NULL,
--   ADD COLUMN IF NOT EXISTS receipt_received_at    TIMESTAMPTZ,  -- AiCore DB now() on receipt arrival!
--   ADD COLUMN IF NOT EXISTS provider_delivered_at  TIMESTAMPTZ,  -- informational only
--   ADD COLUMN IF NOT EXISTS clock_anomaly          BOOLEAN NOT NULL DEFAULT false,
--   ADD COLUMN IF NOT EXISTS fallback_escalated_at  TIMESTAMPTZ;

-- Paid AI RunPaymentGuard hardening columns (applied via ALTER on ai.ai_run_intents)
-- ALTER TABLE ai.ai_run_intents
--   ADD COLUMN IF NOT EXISTS pricing_decision TEXT NOT NULL DEFAULT 'paid'
--       CHECK (pricing_decision IN ('free', 'paid')),
--   ADD COLUMN IF NOT EXISTS protocol_version TEXT NOT NULL DEFAULT 'v2'
--       CHECK (protocol_version IN ('v1', 'v2')),
--   ADD COLUMN IF NOT EXISTS settlement_basis TEXT
--       CHECK (settlement_basis IN ('metered', 'conservative_timeout'));

-- One payment -> at most ONE visible publication (prevents regenerate/retry reusing captured intent!)
CREATE TABLE IF NOT EXISTS ai.ai_publications (
    publication_id  UUID PRIMARY KEY,
    tenant_scope    TEXT NOT NULL,
    intent_id       UUID NOT NULL UNIQUE,
    intent_version  BIGINT NOT NULL,
    task_id         UUID NOT NULL,
    task_revision   INTEGER NOT NULL,
    delivery_id     TEXT NOT NULL UNIQUE,
    published_ref   TEXT,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ControLLM unique leaf-event cost ledger & single-funding invariant (Opus Round 2)
CREATE TABLE IF NOT EXISTS ai.cllm_cost_leaf_events (
    leaf_id           UUID PRIMARY KEY,
    tenant_scope      TEXT NOT NULL,
    provider          TEXT NOT NULL,
    provider_leaf_id  TEXT NOT NULL,
    source_channel    TEXT NOT NULL, -- attribute only (e.g. 'http_response', 'loqum_relay', 'webhook')
    run_id            UUID NOT NULL,
    attempt_id        TEXT NOT NULL,
    kind              TEXT NOT NULL CHECK (kind IN ('known', 'unknown_placeholder', 'adjustment_delta')),
    adjusts_leaf_id   UUID REFERENCES ai.cllm_cost_leaf_events(leaf_id),
    superseded_by_id  UUID REFERENCES ai.cllm_cost_leaf_events(leaf_id),
    orphan_pending    BOOLEAN NOT NULL DEFAULT false,
    currency          TEXT,
    cost_minor        BIGINT,        -- NULL only when kind = 'unknown_placeholder'
    recorded_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (tenant_scope, provider, provider_leaf_id)
);

-- Every leaf cost/usage unit is funded at most ONCE (capture OR overage usage_fact, never both!)
CREATE TABLE IF NOT EXISTS ai.cllm_funding_allocations (
    leaf_id       UUID PRIMARY KEY REFERENCES ai.cllm_cost_leaf_events(leaf_id) ON DELETE RESTRICT,
    funding_kind  TEXT NOT NULL CHECK (funding_kind IN ('capture', 'usage_fact')),
    funding_ref   TEXT NOT NULL,
    allocated_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

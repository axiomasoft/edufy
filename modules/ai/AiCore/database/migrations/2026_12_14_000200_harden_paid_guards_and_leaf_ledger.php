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
        DB::unprepared(<<<'SQL'
ALTER TABLE ai.ai_run_intents
    DROP CONSTRAINT ai_run_intents_state_domain,
    DROP CONSTRAINT ai_intent_settlement_outcome,
    ALTER COLUMN settlement_outcome TYPE TEXT,
    ADD COLUMN IF NOT EXISTS pricing_decision TEXT NOT NULL DEFAULT 'paid'
        CHECK (pricing_decision IN ('free', 'paid')),
    ADD COLUMN IF NOT EXISTS protocol_version TEXT NOT NULL DEFAULT 'v2'
        CHECK (protocol_version IN ('v1', 'v2')),
    ADD COLUMN IF NOT EXISTS settlement_basis TEXT
        CHECK (settlement_basis IN ('metered', 'conservative_timeout')),
    ADD COLUMN intent_version BIGINT NOT NULL DEFAULT 1,
    ADD COLUMN task_revision INTEGER NOT NULL DEFAULT 1,
    ADD COLUMN prompt_hash TEXT,
    ADD COLUMN route TEXT,
    ADD COLUMN true_up JSONB,
    ADD COLUMN true_up_due_at TIMESTAMPTZ;

UPDATE ai.ai_run_intents SET protocol_version = 'v1' WHERE controllm_plan IS NULL;

ALTER TABLE ai.ai_run_intents
    ADD CONSTRAINT ai_run_intents_state_domain CHECK (state IN
        ('pending_reserve', 'reserve_unknown', 'reserved', 'authorized', 'rejected', 'released', 'captured')),
    ADD CONSTRAINT ai_intent_settlement_outcome CHECK (settlement_outcome IN
        ('pending', 'unknown', 'rejected', 'confirmed', 'provisional_timeout')),
    ADD CONSTRAINT ai_intent_timeout CHECK (
        (settlement_basis IS NOT DISTINCT FROM 'conservative_timeout') =
        (settlement_outcome IS NOT DISTINCT FROM 'provisional_timeout')
        AND (settlement_basis IS DISTINCT FROM 'conservative_timeout'
            OR (state = 'captured' AND settlement_action = 'capture' AND true_up IS NOT NULL)));

-- Free catalog admissions have no reservation or intent. Never backfill them from cost.
ALTER TABLE ai.ai_tasks
    ADD COLUMN pricing_decision TEXT CHECK (pricing_decision IN ('free', 'paid')),
    ADD COLUMN task_revision INTEGER NOT NULL DEFAULT 1;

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

-- The FK cannot name a leaf that has not arrived yet.
ALTER TABLE ai.cllm_cost_leaf_events ADD COLUMN pending_adjusts_provider_leaf_id TEXT;
CREATE INDEX cllm_leaf_run ON ai.cllm_cost_leaf_events (tenant_scope, run_id);
SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        DB::unprepared(<<<'SQL'
-- Refuse to discard billing evidence on a live installation.
ALTER TABLE ai.ai_publications ADD CHECK (false);
ALTER TABLE ai.cllm_cost_leaf_events ADD CHECK (false);
ALTER TABLE ai.ai_run_intents ADD CONSTRAINT ai_intent_rollback_empty CHECK (false);
DROP TABLE ai.cllm_funding_allocations, ai.cllm_cost_leaf_events, ai.ai_publications;
ALTER TABLE ai.ai_tasks DROP COLUMN pricing_decision, DROP COLUMN task_revision;
ALTER TABLE ai.ai_run_intents
    DROP CONSTRAINT ai_intent_rollback_empty,
    DROP CONSTRAINT ai_run_intents_state_domain,
    DROP CONSTRAINT ai_intent_settlement_outcome,
    DROP CONSTRAINT ai_intent_timeout,
    DROP COLUMN pricing_decision, DROP COLUMN protocol_version, DROP COLUMN settlement_basis,
    DROP COLUMN intent_version, DROP COLUMN task_revision, DROP COLUMN prompt_hash, DROP COLUMN route,
    DROP COLUMN true_up, DROP COLUMN true_up_due_at,
    ALTER COLUMN settlement_outcome TYPE VARCHAR(10);
ALTER TABLE ai.ai_run_intents
    ADD CONSTRAINT ai_run_intents_state_domain CHECK (state IN
        ('pending_reserve', 'reserve_unknown', 'reserved', 'rejected', 'released', 'captured')),
    ADD CONSTRAINT ai_intent_settlement_outcome CHECK (settlement_outcome IN ('pending', 'unknown', 'rejected', 'confirmed'));
SQL);
    }
};

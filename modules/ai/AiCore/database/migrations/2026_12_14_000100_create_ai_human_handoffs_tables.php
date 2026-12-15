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

CREATE OR REPLACE FUNCTION ai.reject_handoff_event_mutation() RETURNS trigger LANGUAGE plpgsql
    SET search_path = pg_catalog, pg_temp AS $$
BEGIN
    RAISE EXCEPTION 'ai_human_handoff_events is append-only';
END;
$$;

CREATE TRIGGER handoff_events_append_only BEFORE UPDATE OR DELETE OR TRUNCATE
    ON ai.ai_human_handoff_events FOR EACH STATEMENT
    EXECUTE FUNCTION ai.reject_handoff_event_mutation();

ALTER TABLE ai.ai_crisis_events
    -- Preserve the same precision on both sides of the database-clock SLA.
    ALTER COLUMN detected_at TYPE TIMESTAMPTZ(6),
    ADD COLUMN IF NOT EXISTS sla_seconds INTEGER NOT NULL DEFAULT 300 CHECK (sla_seconds > 0),
    ADD COLUMN IF NOT EXISTS escalation_deadline_at TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS receipt_received_at TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS provider_delivered_at TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS clock_anomaly BOOLEAN NOT NULL DEFAULT false,
    ADD COLUMN IF NOT EXISTS fallback_escalated_at TIMESTAMPTZ;

-- Preserve existing detections. Never infer a verified receipt from a legacy notification timestamp.
UPDATE ai.ai_crisis_events
SET escalation_deadline_at = detected_at + (sla_seconds * interval '1 second')
WHERE escalation_deadline_at IS NULL;
ALTER TABLE ai.ai_crisis_events ALTER COLUMN escalation_deadline_at SET NOT NULL;

CREATE OR REPLACE FUNCTION ai.snapshot_crisis_deadline() RETURNS trigger LANGUAGE plpgsql
    SET search_path = pg_catalog, pg_temp AS $$
BEGIN
    NEW.detected_at := now();
    NEW.escalation_deadline_at := NEW.detected_at + (NEW.sla_seconds * interval '1 second');
    RETURN NEW;
END;
$$;

CREATE TRIGGER crisis_detection_clock BEFORE INSERT ON ai.ai_crisis_events
    FOR EACH ROW EXECUTE FUNCTION ai.snapshot_crisis_deadline();

CREATE INDEX ai_crisis_pending_deadline ON ai.ai_crisis_events (escalation_deadline_at)
    WHERE receipt_received_at IS NULL AND fallback_escalated_at IS NULL;
SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');

        DB::unprepared(<<<'SQL'
DROP TRIGGER crisis_detection_clock ON ai.ai_crisis_events;
DROP FUNCTION ai.snapshot_crisis_deadline();
DROP INDEX ai.ai_crisis_pending_deadline;
ALTER TABLE ai.ai_crisis_events
    DROP COLUMN fallback_escalated_at, DROP COLUMN clock_anomaly, DROP COLUMN provider_delivered_at,
    DROP COLUMN receipt_received_at, DROP COLUMN escalation_deadline_at, DROP COLUMN sla_seconds;
DROP TABLE ai.ai_human_handoff_events;
DROP FUNCTION ai.reject_handoff_event_mutation();
DROP TABLE ai.ai_human_handoffs;
SQL);
    }
};

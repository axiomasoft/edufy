-- B1.1 technical schema `integration` (contracts.md E1/R2, 02-B.md B1.1 steps 2-4). Applied by `tools/bin/db provision`
-- as integration_owner (NOLOGIN): every object below is owned by integration_owner. Idempotent (IF NOT EXISTS /
-- CREATE OR REPLACE). No role gets a privilege on a table: the runtime LOGINs reach the transport only through the
-- SECURITY DEFINER functions int_append / int_claim / int_ack / int_retry; the catalog functions int_publish_catalog /
-- int_backfill / int_tombstone accept only the platform_maintenance session (Platform: owner of the catalog and of the
-- transport maintenance). The caller's service is the session user, resolved through int_service_roles (written by
-- provisioning: <schema>_runtime -> service id), never a parameter. No broker, no LISTEN/NOTIFY.

CREATE TABLE IF NOT EXISTS int_service_roles (
    role_name name PRIMARY KEY,
    service text NOT NULL CHECK (service ~ '^[a-z][a-z0-9_]*$')
);

-- Versioned catalog: a version is immutable once published (digest of the compiled catalog document). A digest may
-- repeat (re-publishing an older catalog after a newer one is a new version: the latest version is the current one).
CREATE TABLE IF NOT EXISTS int_catalog_versions (
    version integer PRIMARY KEY,
    digest text NOT NULL,
    published_at timestamptz NOT NULL DEFAULT now(),
    published_by name NOT NULL
);
CREATE TABLE IF NOT EXISTS int_catalog_events (
    version integer NOT NULL REFERENCES int_catalog_versions (version),
    name text NOT NULL,
    schema_version integer NOT NULL CHECK (schema_version >= 1),
    producer text NOT NULL,
    PRIMARY KEY (version, name, schema_version)
);
CREATE TABLE IF NOT EXISTS int_catalog_subscriptions (
    version integer NOT NULL,
    name text NOT NULL,
    schema_version integer NOT NULL,
    consumer_service text NOT NULL,
    consumer_key text NOT NULL CHECK (consumer_key ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$'),
    PRIMARY KEY (version, name, schema_version, consumer_key),
    FOREIGN KEY (version, name, schema_version) REFERENCES int_catalog_events (version, name, schema_version)
);

-- Published events: unique (producer, event_id); the catalog version and so the required recipient set are pinned at
-- the first append.
CREATE TABLE IF NOT EXISTS int_events (
    producer text NOT NULL,
    event_id uuid NOT NULL,
    name text NOT NULL,
    schema_version integer NOT NULL,
    catalog_version integer NOT NULL REFERENCES int_catalog_versions (version),
    school_id uuid NULL,
    envelope jsonb NOT NULL,
    appended_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (producer, event_id)
);
CREATE INDEX IF NOT EXISTS int_events_name_idx ON int_events (name, schema_version, appended_at);

-- Per-consumer deliveries: unique (event_id, consumer_key). States of B1.1: pending -> leased -> completed, retry back
-- to pending; tombstoned for a retired consumer (drained otherwise). Fencing/DLQ: B1.2.
CREATE TABLE IF NOT EXISTS int_deliveries (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    producer text NOT NULL,
    event_id uuid NOT NULL,
    consumer_service text NOT NULL,
    consumer_key text NOT NULL,
    catalog_version integer NOT NULL,
    status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'leased', 'completed', 'tombstoned')),
    attempts integer NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    available_at timestamptz NOT NULL DEFAULT now(),
    lease_token uuid NULL,
    leased_until timestamptz NULL,
    completed_at timestamptz NULL,
    last_error text NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (event_id, consumer_key),
    FOREIGN KEY (producer, event_id) REFERENCES int_events (producer, event_id),
    CHECK ((status = 'leased') = (lease_token IS NOT NULL AND leased_until IS NOT NULL)),
    CHECK ((status = 'completed') = (completed_at IS NOT NULL))
);
CREATE INDEX IF NOT EXISTS int_deliveries_due_idx ON int_deliveries (consumer_key, available_at, id) WHERE status IN ('pending', 'leased');

-- The calling service (session user -> service). Denied (42501) for any role that is not a provisioned runtime LOGIN.
CREATE OR REPLACE FUNCTION int_caller_service() RETURNS text
    LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = integration, pg_temp AS $$
DECLARE v text;
BEGIN
    SELECT service INTO v FROM int_service_roles WHERE role_name = session_user;
    IF v IS NULL THEN
        RAISE EXCEPTION 'integration: role % is not a service runtime', session_user USING ERRCODE = '42501';
    END IF;
    RETURN v;
END $$;

CREATE OR REPLACE FUNCTION int_require_catalog_owner() RETURNS void
    LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = integration, pg_temp AS $$
BEGIN
    IF session_user <> 'platform_maintenance' THEN
        RAISE EXCEPTION 'integration: catalog maintenance is reserved to platform_maintenance (session %)', session_user USING ERRCODE = '42501';
    END IF;
END $$;

-- Publishes a compiled catalog {"events":[{"name","version","producer"}],"subscriptions":[{"name","version","consumer_service","consumer_key"}]}.
-- Same digest as the CURRENT (latest) version -> that version (idempotent); otherwise a new immutable version, also when
-- an older catalog is published again (e.g. a retirement that restores an earlier subscription set).
CREATE OR REPLACE FUNCTION int_publish_catalog(p_catalog jsonb) RETURNS integer
    LANGUAGE plpgsql VOLATILE SECURITY DEFINER SET search_path = integration, pg_temp AS $$
DECLARE v_digest text := md5(p_catalog::text); v_version integer; v_current text;
BEGIN
    PERFORM int_require_catalog_owner();
    LOCK TABLE int_catalog_versions IN SHARE ROW EXCLUSIVE MODE;
    SELECT version, digest INTO v_version, v_current FROM int_catalog_versions ORDER BY version DESC LIMIT 1;
    IF v_current = v_digest THEN
        RETURN v_version;
    END IF;
    v_version := coalesce(v_version, 0) + 1;
    INSERT INTO int_catalog_versions (version, digest, published_by) VALUES (v_version, v_digest, session_user);
    INSERT INTO int_catalog_events (version, name, schema_version, producer)
        SELECT v_version, e->>'name', (e->>'version')::integer, e->>'producer' FROM jsonb_array_elements(p_catalog->'events') e;
    INSERT INTO int_catalog_subscriptions (version, name, schema_version, consumer_service, consumer_key)
        SELECT v_version, s->>'name', (s->>'version')::integer, s->>'consumer_service', s->>'consumer_key'
        FROM jsonb_array_elements(coalesce(p_catalog->'subscriptions', '[]'::jsonb)) s;
    RETURN v_version;
END $$;

-- Producer append. Idempotent on (producer, event_id); pins the current catalog version and its recipient set.
CREATE OR REPLACE FUNCTION int_append(p_event_id uuid, p_name text, p_schema_version integer, p_school_id uuid, p_envelope jsonb) RETURNS integer
    LANGUAGE plpgsql VOLATILE SECURITY DEFINER SET search_path = integration, pg_temp AS $$
DECLARE v_service text := int_caller_service(); v_version integer; v_producer text;
BEGIN
    SELECT catalog_version INTO v_version FROM int_events WHERE producer = v_service AND event_id = p_event_id;
    IF v_version IS NOT NULL THEN
        RETURN v_version;
    END IF;
    SELECT max(version) INTO v_version FROM int_catalog_versions;
    IF v_version IS NULL THEN
        RAISE EXCEPTION 'integration: no catalog published' USING ERRCODE = '55000';
    END IF;
    SELECT producer INTO v_producer FROM int_catalog_events WHERE version = v_version AND name = p_name AND schema_version = p_schema_version;
    IF v_producer IS NULL OR v_producer <> v_service THEN
        RAISE EXCEPTION 'integration: % is not the catalog producer of %/v%', v_service, p_name, p_schema_version USING ERRCODE = '42501';
    END IF;
    IF p_envelope->>'event_id' IS DISTINCT FROM p_event_id::text OR p_envelope->>'name' IS DISTINCT FROM p_name
       OR p_envelope->>'producer' IS DISTINCT FROM v_service OR (p_envelope->>'version')::integer IS DISTINCT FROM p_schema_version THEN
        RAISE EXCEPTION 'integration: envelope does not match the appended event' USING ERRCODE = '22023';
    END IF;
    INSERT INTO int_events (producer, event_id, name, schema_version, catalog_version, school_id, envelope)
        VALUES (v_service, p_event_id, p_name, p_schema_version, v_version, p_school_id, p_envelope)
        ON CONFLICT (producer, event_id) DO NOTHING;
    IF NOT FOUND THEN
        SELECT catalog_version INTO v_version FROM int_events WHERE producer = v_service AND event_id = p_event_id;
        RETURN v_version;
    END IF;
    INSERT INTO int_deliveries (producer, event_id, consumer_service, consumer_key, catalog_version)
        SELECT v_service, p_event_id, s.consumer_service, s.consumer_key, v_version FROM int_catalog_subscriptions s
        WHERE s.version = v_version AND s.name = p_name AND s.schema_version = p_schema_version
        ON CONFLICT (event_id, consumer_key) DO NOTHING;
    RETURN v_version;
END $$;

-- Consumer claim: only deliveries of the caller's own service; a consumer key never assigned to the caller in any
-- catalog version is denied (42501). A retired consumer still drains its pinned deliveries.
CREATE OR REPLACE FUNCTION int_claim(p_consumer_key text, p_limit integer, p_lease_seconds integer)
    RETURNS TABLE (delivery_id bigint, event_id uuid, envelope jsonb, attempts integer, lease_token uuid)
    LANGUAGE plpgsql VOLATILE SECURITY DEFINER SET search_path = integration, pg_temp AS $$
DECLARE v_service text := int_caller_service(); v_token uuid := gen_random_uuid();
BEGIN
    IF NOT EXISTS (SELECT 1 FROM int_catalog_subscriptions s WHERE s.consumer_key = p_consumer_key AND s.consumer_service = v_service) THEN
        RAISE EXCEPTION 'integration: consumer % is not assigned to %', p_consumer_key, v_service USING ERRCODE = '42501';
    END IF;
    IF p_limit < 1 OR p_limit > 500 OR p_lease_seconds < 1 OR p_lease_seconds > 3600 THEN
        RAISE EXCEPTION 'integration: claim limit/lease out of range' USING ERRCODE = '22023';
    END IF;
    RETURN QUERY
    WITH due AS (
        SELECT d.id FROM int_deliveries d
        WHERE d.consumer_key = p_consumer_key AND d.consumer_service = v_service
          AND ((d.status = 'pending' AND d.available_at <= now()) OR (d.status = 'leased' AND d.leased_until < now()))
        ORDER BY d.available_at, d.id LIMIT p_limit FOR UPDATE SKIP LOCKED
    ), leased AS (
        UPDATE int_deliveries d SET status = 'leased', lease_token = v_token, leased_until = now() + make_interval(secs => p_lease_seconds),
            attempts = d.attempts + 1
        FROM due WHERE d.id = due.id
        RETURNING d.id, d.producer, d.event_id, d.attempts, d.lease_token
    )
    SELECT l.id, l.event_id, e.envelope, l.attempts, l.lease_token
    FROM leased l JOIN int_events e ON e.producer = l.producer AND e.event_id = l.event_id ORDER BY l.id;
END $$;

CREATE OR REPLACE FUNCTION int_ack(p_delivery_id bigint, p_lease_token uuid) RETURNS boolean
    LANGUAGE plpgsql VOLATILE SECURITY DEFINER SET search_path = integration, pg_temp AS $$
DECLARE v_service text := int_caller_service();
BEGIN
    UPDATE int_deliveries SET status = 'completed', completed_at = now(), lease_token = NULL, leased_until = NULL, last_error = NULL
        WHERE id = p_delivery_id AND consumer_service = v_service AND status = 'leased' AND lease_token = p_lease_token;
    RETURN FOUND;
END $$;

CREATE OR REPLACE FUNCTION int_retry(p_delivery_id bigint, p_lease_token uuid, p_delay_seconds integer, p_error text) RETURNS boolean
    LANGUAGE plpgsql VOLATILE SECURITY DEFINER SET search_path = integration, pg_temp AS $$
DECLARE v_service text := int_caller_service();
BEGIN
    UPDATE int_deliveries SET status = 'pending', lease_token = NULL, leased_until = NULL,
            available_at = now() + make_interval(secs => greatest(0, least(p_delay_seconds, 86400))), last_error = left(p_error, 200)
        WHERE id = p_delivery_id AND consumer_service = v_service AND status = 'leased' AND lease_token = p_lease_token;
    RETURN FOUND;
END $$;

-- Explicit backfill for a subscriber added after events were pinned: its deliveries for events of the subscribed
-- name/version appended since p_since (catalog maintenance only; the pinned recipient set of old events is not
-- changed implicitly).
CREATE OR REPLACE FUNCTION int_backfill(p_consumer_key text, p_since timestamptz) RETURNS integer
    LANGUAGE plpgsql VOLATILE SECURITY DEFINER SET search_path = integration, pg_temp AS $$
DECLARE v_version integer; v_count integer;
BEGIN
    PERFORM int_require_catalog_owner();
    SELECT max(version) INTO v_version FROM int_catalog_versions;
    INSERT INTO int_deliveries (producer, event_id, consumer_service, consumer_key, catalog_version)
        SELECT e.producer, e.event_id, s.consumer_service, s.consumer_key, v_version
        FROM int_catalog_subscriptions s JOIN int_events e ON e.name = s.name AND e.schema_version = s.schema_version
        WHERE s.version = v_version AND s.consumer_key = p_consumer_key AND e.appended_at >= p_since
        ON CONFLICT (event_id, consumer_key) DO NOTHING;
    GET DIAGNOSTICS v_count = ROW_COUNT;
    RETURN v_count;
END $$;

-- Tombstone the undelivered deliveries of a consumer that is retired (absent from the current catalog version).
CREATE OR REPLACE FUNCTION int_tombstone(p_consumer_key text) RETURNS integer
    LANGUAGE plpgsql VOLATILE SECURITY DEFINER SET search_path = integration, pg_temp AS $$
DECLARE v_version integer; v_count integer;
BEGIN
    PERFORM int_require_catalog_owner();
    SELECT max(version) INTO v_version FROM int_catalog_versions;
    IF EXISTS (SELECT 1 FROM int_catalog_subscriptions WHERE version = v_version AND consumer_key = p_consumer_key) THEN
        RAISE EXCEPTION 'integration: consumer % is still subscribed in catalog v%', p_consumer_key, v_version USING ERRCODE = '55000';
    END IF;
    UPDATE int_deliveries SET status = 'tombstoned', lease_token = NULL, leased_until = NULL
        WHERE consumer_key = p_consumer_key AND status IN ('pending', 'leased');
    GET DIAGNOSTICS v_count = ROW_COUNT;
    RETURN v_count;
END $$;

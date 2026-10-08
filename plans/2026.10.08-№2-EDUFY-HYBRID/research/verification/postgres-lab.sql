-- Mechanism fixtures, not Edufy migrations or production-ready capabilities.
-- Execute only in the disposable edufy_architecture_test database.
DO $$ BEGIN
  IF current_database() <> 'edufy_architecture_test' THEN RAISE EXCEPTION 'wrong_lab_database'; END IF;
END $$;
CREATE ROLE gov_owner NOLOGIN;
CREATE ROLE files_owner NOLOGIN;
CREATE ROLE identity_owner NOLOGIN;
CREATE ROLE delivery_owner NOLOGIN;
CREATE ROLE files_cap NOLOGIN;
CREATE ROLE identity_cap NOLOGIN;
CREATE ROLE gov_runtime LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOBYPASSRLS;
CREATE ROLE files_runtime LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOBYPASSRLS;
CREATE ROLE identity_runtime LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOBYPASSRLS;
CREATE ROLE outsider_runtime LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOBYPASSRLS;
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
CREATE SCHEMA government AUTHORIZATION gov_owner;
CREATE SCHEMA files AUTHORIZATION files_owner;
CREATE SCHEMA identity AUTHORIZATION identity_owner;
CREATE SCHEMA integration AUTHORIZATION delivery_owner;

SET ROLE gov_owner;
CREATE TABLE government.approvals(id text PRIMARY KEY, file_id text NOT NULL);
CREATE TABLE government.refs(id text PRIMARY KEY, principal_id text NOT NULL);
CREATE TABLE government.inbox(event_id text PRIMARY KEY);
CREATE TABLE government.effects(event_id text PRIMARY KEY, value int NOT NULL);
RESET ROLE;
SET ROLE files_owner;
CREATE TABLE files.assets(id text PRIMARY KEY, verdict text NOT NULL, revision int NOT NULL);
CREATE TABLE files.prepared(id text PRIMARY KEY, caller name NOT NULL, target text NOT NULL,
 file_id text NOT NULL REFERENCES files.assets, revision int NOT NULL, used bool NOT NULL DEFAULT false);
CREATE TABLE files.bindings(file_id text PRIMARY KEY REFERENCES files.assets, target text NOT NULL);
CREATE TABLE files.outbox(operation_id text PRIMARY KEY, kind text NOT NULL);
INSERT INTO files.assets VALUES ('f1','clean',1),('f2','clean',1),('f3','clean',1),('f4','clean',1);
INSERT INTO files.prepared(id,caller,target,file_id,revision) VALUES
 ('p1','gov_runtime','a1','f1',1),('p2','gov_runtime','a2','f2',1),
 ('p3','gov_runtime','a3','f3',1),('p4','gov_runtime','a4','f4',1),
 ('p5','gov_runtime','competing','f4',1);
RESET ROLE;
SET ROLE identity_owner;
CREATE TABLE identity.principals(id text PRIMARY KEY, merged_into text NULL);
INSERT INTO identity.principals VALUES ('u1',NULL),('u2',NULL),('u3',NULL),('canonical',NULL);
RESET ROLE;
SET ROLE delivery_owner;
CREATE TABLE integration.deliveries(event_id text NOT NULL, consumer name NOT NULL,
 token text NOT NULL, status text NOT NULL DEFAULT 'pending', lease_until timestamptz NOT NULL,
 PRIMARY KEY(event_id,consumer));
INSERT INTO integration.deliveries VALUES
 ('e1','gov_runtime','token-new','pending',clock_timestamp()+interval '1 hour'),
 ('e2','gov_runtime','token-live','pending',clock_timestamp()+interval '1 hour'),
 ('e3','gov_runtime','token-live','pending',clock_timestamp()+interval '1 hour');
CREATE TABLE integration.catalog(version int, consumer name, PRIMARY KEY(version,consumer));
CREATE TABLE integration.events(id text PRIMARY KEY, catalog_version int NOT NULL);
CREATE TABLE integration.pinned(event_id text REFERENCES integration.events, consumer name,
 PRIMARY KEY(event_id,consumer));
INSERT INTO integration.catalog VALUES (1,'gov_runtime'),(1,'files_runtime');
RESET ROLE;

GRANT USAGE ON SCHEMA government TO gov_runtime;
GRANT SELECT,INSERT,UPDATE,DELETE ON ALL TABLES IN SCHEMA government TO gov_runtime;
GRANT USAGE ON SCHEMA files TO files_runtime,gov_runtime,outsider_runtime,files_cap;
GRANT SELECT ON files.assets,files.prepared,files.bindings,files.outbox TO files_runtime;
GRANT UPDATE(verdict,revision) ON files.assets TO files_runtime;
GRANT SELECT ON files.assets,files.prepared,files.bindings TO files_cap;
GRANT UPDATE(id) ON files.assets TO files_cap;
GRANT UPDATE(used) ON files.prepared TO files_cap;
GRANT INSERT ON files.bindings,files.outbox TO files_cap;
GRANT USAGE ON SCHEMA identity TO identity_runtime,gov_runtime,identity_cap;
GRANT SELECT,UPDATE ON identity.principals TO identity_runtime;
GRANT SELECT ON identity.principals TO identity_cap;
GRANT UPDATE(id) ON identity.principals TO identity_cap;
GRANT USAGE ON SCHEMA integration TO gov_runtime,outsider_runtime;

BEGIN;
CREATE FUNCTION files.bind_v1(operation text) RETURNS text LANGUAGE plpgsql SECURITY DEFINER
SET search_path=pg_catalog,files,pg_temp AS $$
DECLARE p files.prepared%ROWTYPE; a files.assets%ROWTYPE;
BEGIN
 SELECT * INTO p FROM files.prepared WHERE id=operation FOR UPDATE;
 IF NOT FOUND OR p.caller<>session_user THEN RAISE EXCEPTION 'caller_or_operation_denied' USING ERRCODE='42501'; END IF;
 IF p.used THEN RAISE EXCEPTION 'operation_already_consumed' USING ERRCODE='23514'; END IF;
 SELECT * INTO a FROM files.assets WHERE id=p.file_id FOR UPDATE;
 IF NOT FOUND OR a.verdict<>'clean' OR a.revision<>p.revision THEN
  RAISE EXCEPTION 'file_not_current_clean' USING ERRCODE='23514'; END IF;
 INSERT INTO files.bindings VALUES(p.file_id,p.target);
 UPDATE files.prepared SET used=true WHERE id=operation;
 INSERT INTO files.outbox VALUES(operation,'file_bound');
 RETURN p.file_id;
END $$;
ALTER FUNCTION files.bind_v1(text) OWNER TO files_cap;
REVOKE ALL ON FUNCTION files.bind_v1(text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION files.bind_v1(text) TO gov_runtime;
COMMIT;

BEGIN;
CREATE FUNCTION identity.assert_canonical_v1(principal text) RETURNS void LANGUAGE plpgsql SECURITY DEFINER
SET search_path=pg_catalog,identity,pg_temp AS $$
DECLARE alias_id text;
BEGIN
 IF session_user<>'gov_runtime' THEN RAISE EXCEPTION 'caller_denied' USING ERRCODE='42501'; END IF;
 SELECT merged_into INTO alias_id FROM identity.principals WHERE id=principal FOR SHARE;
 IF NOT FOUND OR alias_id IS NOT NULL THEN RAISE EXCEPTION 'not_canonical' USING ERRCODE='23514'; END IF;
END $$;
ALTER FUNCTION identity.assert_canonical_v1(text) OWNER TO identity_cap;
REVOKE ALL ON FUNCTION identity.assert_canonical_v1(text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION identity.assert_canonical_v1(text) TO gov_runtime;
COMMIT;

BEGIN;
CREATE FUNCTION integration.begin_v1(event text, claim text) RETURNS bool LANGUAGE plpgsql SECURITY DEFINER
SET search_path=pg_catalog,integration,pg_temp AS $$
DECLARE d integration.deliveries%ROWTYPE;
BEGIN
 SELECT * INTO d FROM integration.deliveries WHERE event_id=event AND consumer=session_user FOR UPDATE;
 IF NOT FOUND OR d.token<>claim OR d.lease_until<=clock_timestamp() THEN
  RAISE EXCEPTION 'stale_or_foreign_claim' USING ERRCODE='23514'; END IF;
 RETURN d.status<>'done';
END $$;
CREATE FUNCTION integration.ack_v1(event text, claim text) RETURNS void LANGUAGE plpgsql SECURITY DEFINER
SET search_path=pg_catalog,integration,pg_temp AS $$
BEGIN
 UPDATE integration.deliveries SET status='done' WHERE event_id=event AND consumer=session_user AND token=claim;
 IF NOT FOUND THEN RAISE EXCEPTION 'stale_or_foreign_ack' USING ERRCODE='23514'; END IF;
END $$;
ALTER FUNCTION integration.begin_v1(text,text) OWNER TO delivery_owner;
ALTER FUNCTION integration.ack_v1(text,text) OWNER TO delivery_owner;
REVOKE ALL ON FUNCTION integration.begin_v1(text,text),integration.ack_v1(text,text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION integration.begin_v1(text,text),integration.ack_v1(text,text) TO gov_runtime;
COMMIT;

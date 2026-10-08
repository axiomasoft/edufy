#!/usr/bin/env python3
"""Disposable SQL mechanism proof; never uses Edufy .env, containers or databases.

Only the new labelled container is stopped. Its data lives in tmpfs; stopped
container metadata is retained because automatic deletion is unavailable here.
"""
import hashlib
import json
import os
from pathlib import Path
import select
import subprocess
import time
import uuid

HERE = Path(__file__).resolve().parent
RUN = uuid.uuid4().hex[:12]
NAME = 'edufy-arch-pg-' + RUN
DATABASE = 'edufy_architecture_test'
IMAGE = 'postgres:16-alpine'
results = []
sessions = []
resource = {}

def cli(args, **kwargs):
    return subprocess.run(args, text=True, capture_output=True, timeout=kwargs.pop('timeout', 12), **kwargs)

def command(role='postgres', app='lab-once'):
    return ['docker','exec','--env','PGAPPNAME='+app,'-i',NAME,'psql','-X','-q','-A','-t',
            '-h','127.0.0.1','-U',role,'-d',DATABASE,'-v','ON_ERROR_STOP=1','-v','VERBOSITY=verbose']

def sql(statement, role='postgres', error=None):
    result = cli(command(role), input=statement)
    if error is None:
        if result.returncode:
            raise RuntimeError(result.stderr)
    elif result.returncode == 0 or error not in result.stderr:
        raise AssertionError(f'Expected SQLSTATE {error}, received {result.returncode}: {result.stderr}')
    return result.stdout.strip()

def check(name, ok, evidence):
    results.append({'case':name,'passed':bool(ok),'observed':evidence})
    if not ok:
        raise AssertionError(name+': '+str(evidence))

class Session:
    def __init__(self, role, statement, marker=True):
        self.name = 'lab-' + uuid.uuid4().hex[:10]
        self.p = subprocess.Popen(command(role, self.name), stdin=subprocess.PIPE,
            stdout=subprocess.PIPE, stderr=subprocess.PIPE, bufsize=0)
        sessions.append(self)
        self.p.stdin.write((statement + ("\nSELECT 'LAB_READY';\n" if marker else '\n')).encode())
        self.p.stdin.flush()
        if marker:
            data = b''
            end = time.monotonic()+6
            while b'LAB_READY' not in data and time.monotonic()<end:
                ready, _, _ = select.select([self.p.stdout], [], [], .15)
                if ready:
                    chunk = os.read(self.p.stdout.fileno(), 8192)
                    if not chunk:
                        raise RuntimeError(self.p.stderr.read().decode())
                    data += chunk
            if b'LAB_READY' not in data:
                raise RuntimeError('Lab session did not reach explicit readiness marker')

    def finish(self, commit=True, expected_error=None):
        tail = ('COMMIT;\n' if commit else 'ROLLBACK;\n')+'\\q\n'
        try:
            out, err = self.p.communicate(tail.encode(), timeout=8)
        except BrokenPipeError:
            out, err = self.p.communicate(timeout=8)
        if expected_error:
            if self.p.returncode == 0 or expected_error not in err.decode():
                raise AssertionError(err.decode())
        elif self.p.returncode:
            raise RuntimeError(err.decode())
        return out.decode(), err.decode()

    def wait_locked(self):
        for _ in range(30):
            count = sql("SELECT count(*) FROM pg_stat_activity WHERE application_name='"+self.name+"' AND wait_event_type='Lock'")
            if count == '1':
                return
            if self.p.poll() is not None:
                raise RuntimeError(self.p.stderr.read().decode())
            time.sleep(.05)
        raise RuntimeError('Expected real database lock wait was not observed')

def consume(event, token):
    return f"""BEGIN;
    DO $$ BEGIN
      IF integration.begin_v1('{event}','{token}') THEN
        INSERT INTO government.inbox VALUES('{event}') ON CONFLICT DO NOTHING;
        IF FOUND THEN INSERT INTO government.effects VALUES('{event}',1); END IF;
        PERFORM integration.ack_v1('{event}','{token}');
      END IF;
    END $$;
    COMMIT;"""

exit_code = 0
created = False
try:
    inspected = cli(['docker','image','inspect',IMAGE,'--format','{{.Id}}'])
    if inspected.returncode:
        raise RuntimeError('Existing PostgreSQL 16 image is required; no pull performed')
    resource['image_id'] = inspected.stdout.strip()
    launched = cli(['docker','run','-d','--name',NAME,'--label','edufy.architecture-proof='+RUN,
        '--pull','never','--network','none','--read-only',
        '--tmpfs','/var/lib/postgresql/data:rw,mode=0700','--tmpfs','/var/run/postgresql:rw,mode=0777',
        '--tmpfs','/tmp:rw,mode=1777','--env','POSTGRES_DB='+DATABASE,
        '--env','POSTGRES_HOST_AUTH_METHOD=trust',resource['image_id']])
    if launched.returncode:
        raise RuntimeError(launched.stderr)
    created = True
    resource.update(container=NAME, container_id=launched.stdout.strip(), database=DATABASE,
        network='none', published_ports=[], data_storage='tmpfs', host_data_mounts=[])
    for _ in range(80):
        ready = cli(['docker','exec',NAME,'pg_isready','-h','127.0.0.1','-U','postgres','-d',DATABASE])
        if ready.returncode == 0:
            break
        time.sleep(.1)
    else:
        raise RuntimeError('Disposable PostgreSQL did not become ready')
    identity = sql("SELECT current_database()||'|'||session_user||'|'||current_setting('server_version')")
    check('isolated_database_identity', identity.startswith(DATABASE+'|postgres|16.'), identity)
    sql((HERE/'postgres-lab.sql').read_text())

    check('runtime_login_is_not_owner', sql('SELECT session_user||\'|\'||current_user','gov_runtime') == 'gov_runtime|gov_runtime', 'Direct LOGIN, no SET ROLE impersonation')
    for name, query, role in [
        ('foreign_select_denied','SELECT * FROM files.assets','gov_runtime'),
        ('foreign_write_denied',"UPDATE files.assets SET verdict='clean'",'gov_runtime'),
        ('foreign_ddl_denied','CREATE TABLE files.illegal(id int)','gov_runtime'),
        ('public_execute_denied',"SELECT files.bind_v1('p1')",'outsider_runtime'),
        ('role_escalation_denied','SET ROLE files_owner','gov_runtime')]:
        sql(query,role,error='42501');check(name,True,'SQLSTATE 42501')
    sql("BEGIN; SELECT files.bind_v1('p1'); INSERT INTO government.approvals VALUES('a1','f1'); ROLLBACK;",'gov_runtime')
    rollback = sql("SELECT (SELECT count(*) FROM files.bindings)||'|'||(SELECT count(*) FROM files.outbox)||'|'||(SELECT count(*) FROM government.approvals)||'|'||(SELECT used FROM files.prepared WHERE id='p1')")
    check('K2_cross_schema_rollback_and_owner_outbox', rollback=='0|0|0|false', rollback)

    held = Session('gov_runtime',"BEGIN; SELECT files.bind_v1('p1'); INSERT INTO government.approvals VALUES('a1','f1');")
    sql("SET lock_timeout='150ms'; UPDATE files.assets SET verdict='revoked',revision=2 WHERE id='f1'",'files_runtime',error='55P03')
    check('K2_approval_holds_conflicting_lock',True,'Files revoke hit SQLSTATE 55P03 while approval transaction was open')
    held.finish()
    sql("UPDATE files.assets SET verdict='revoked',revision=2 WHERE id='f1'",'files_runtime')
    check('K2_later_revocation_is_distinct_effect',sql("SELECT (SELECT count(*) FROM government.approvals WHERE id='a1')||'|'||(SELECT verdict FROM files.assets WHERE id='f1')")=='1|revoked','Approval committed first; later revoke does not retroactively undo approval')

    revoke = Session('files_runtime',"BEGIN; UPDATE files.assets SET verdict='revoked',revision=2 WHERE id='f2';")
    approval = Session('gov_runtime',"BEGIN; SELECT files.bind_v1('p2'); INSERT INTO government.approvals VALUES('a2','f2');",marker=False)
    approval.wait_locked();revoke.finish();approval.finish(expected_error='23514')
    check('K2_revoke_first_rejects_waiting_approval',sql("SELECT count(*) FROM government.approvals WHERE id='a2'")=='0','Observed Lock wait, then fresh verdict rejected; SQLSTATE 23514')

    sql("UPDATE files.assets SET verdict='revoked',revision=2 WHERE id='f3'",'files_runtime')
    sql("CREATE TEMP TABLE assets(id text,verdict text,revision int); INSERT INTO assets VALUES('f3','clean',1); SET search_path=pg_temp,files; SELECT files.bind_v1('p3');",'gov_runtime',error='23514')
    check('K2_temp_object_shadow_cannot_forge_clean_verdict',True,'Real schema-qualified revoked file wins over temp assets')
    sql("SELECT files.bind_v1('p4')",'gov_runtime')
    sql("SELECT files.bind_v1('p5')",'gov_runtime',error='23505')
    sql("SELECT files.bind_v1('p4')",'gov_runtime',error='23514')
    check('K2_exclusive_binding_and_single_use',sql("SELECT count(*) FROM files.bindings WHERE file_id='f4'")=='1','Competing target rejected; consumed operation cannot authorize another transition')

    ref = Session('gov_runtime',"BEGIN; SELECT identity.assert_canonical_v1('u1'); INSERT INTO government.refs VALUES('r1','u1');")
    sql("SET lock_timeout='150ms'; UPDATE identity.principals SET merged_into='canonical' WHERE id='u1'",'identity_runtime',error='55P03')
    ref.finish();sql("UPDATE identity.principals SET merged_into='canonical' WHERE id='u1'",'identity_runtime')
    sql("SELECT identity.assert_canonical_v1('u1')",'gov_runtime',error='23514')
    check('K1_reference_then_merge',sql("SELECT count(*) FROM government.refs WHERE id='r1'")=='1','Reference serialized before merge; new reference to merged ID rejected')
    merge = Session('identity_runtime',"BEGIN; UPDATE identity.principals SET merged_into='canonical' WHERE id='u2';")
    ref = Session('gov_runtime',"BEGIN; SELECT identity.assert_canonical_v1('u2'); INSERT INTO government.refs VALUES('r2','u2');",marker=False)
    ref.wait_locked();merge.finish();ref.finish(expected_error='23514')
    sql("SELECT identity.assert_canonical_v1('missing')",'gov_runtime',error='23514')
    check('K1_merge_then_reference_and_missing_id',sql("SELECT count(*) FROM government.refs WHERE id='r2'")=='0','Waiting caller observes merge; absent ID rejected too')

    sql(consume('e1','token-old'),'gov_runtime',error='23514')
    check('E1_stale_claim_denied_before_effect',sql("SELECT count(*) FROM government.effects WHERE event_id='e1'")=='0','SQLSTATE 23514 before INSERT')
    consumer = Session('gov_runtime',"BEGIN; SELECT integration.begin_v1('e2','token-live'); INSERT INTO government.inbox VALUES('e2'); INSERT INTO government.effects VALUES('e2',1);")
    killed = sql("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE application_name='"+consumer.name+"' AND datname=current_database()")
    consumer.p.communicate(timeout=8)
    state = sql("SELECT (SELECT count(*) FROM government.inbox WHERE event_id='e2')||'|'||(SELECT count(*) FROM government.effects WHERE event_id='e2')||'|'||(SELECT status FROM integration.deliveries WHERE event_id='e2')")
    check('E1_backend_crash_rolls_back_inbox_effect',killed=='t' and state=='0|0|pending',state)
    sql(consume('e2','token-live'),'gov_runtime');sql(consume('e2','token-live'),'gov_runtime')
    check('E1_retry_and_duplicate_do_not_repeat_effect',sql("SELECT count(*) FROM government.effects WHERE event_id='e2'")=='1','Same event delivered twice, one local effect')

    active = Session('gov_runtime',"BEGIN; SELECT integration.begin_v1('e3','token-live'); INSERT INTO government.inbox VALUES('e3'); INSERT INTO government.effects VALUES('e3',1); SELECT integration.ack_v1('e3','token-live');")
    sql("SET lock_timeout='150ms'; UPDATE integration.deliveries SET token='stolen' WHERE event_id='e3'",error='55P03')
    active.finish();check('E1_reclaim_cannot_cross_active_effect_lock',True,'Reclaim blocked until handler commit')
    sql("INSERT INTO integration.deliveries VALUES ('e4','gov_runtime','t4','pending',clock_timestamp()+interval '1 hour'),('e4','files_runtime','t4','pending',clock_timestamp()+interval '1 hour')")
    sql(consume('e4','t4'),'gov_runtime')
    check('E1_other_consumer_remains_independent',sql("SELECT status FROM integration.deliveries WHERE event_id='e4' AND consumer='files_runtime'")=='pending','Government completion did not consume Files delivery')

    publish="""WITH new_event AS (
        INSERT INTO integration.events VALUES('published-1',1) ON CONFLICT DO NOTHING RETURNING id,catalog_version
      ) INSERT INTO integration.pinned SELECT e.id,c.consumer FROM new_event e JOIN integration.catalog c ON c.version=e.catalog_version;"""
    sql(publish);sql("INSERT INTO integration.catalog VALUES(1,'outsider_runtime')");sql(publish)
    check('E1_recipient_set_pinned_on_first_publication',sql("SELECT count(*) FROM integration.pinned WHERE event_id='published-1'")=='2','Retry after catalog mutation did not add a recipient')
except Exception as error:
    exit_code = 1
    results.append({'case':'unexpected_harness_failure','passed':False,'observed':str(error)})
finally:
    for session in sessions:
        if session.p.poll() is None:
            try:
                session.finish(commit=False)
            except Exception:
                session.p.terminate()
    if created:
        # No other container or existing database is targeted.
        identity = cli(['docker','inspect',NAME,'--format','{{index .Config.Labels "edufy.architecture-proof"}}'])
        if identity.returncode == 0 and identity.stdout.strip() == RUN:
            stopped = cli(['docker','stop','--time','2',NAME],timeout=8)
            resource['stopped'] = stopped.returncode == 0
            resource['metadata_retained'] = True
            state = cli(['docker','inspect',NAME,'--format','{{.State.Running}}'])
            resource['verified_not_running'] = state.returncode == 0 and state.stdout.strip() == 'false'
        else:
            resource['cleanup_error'] = 'Label verification failed; refused to touch resource'
            exit_code = 1
    result = {'scope':'Synthetic SQL mechanism proof, not production K1/K2/E1 implementation',
        'sql_fixture_sha256':hashlib.sha256((HERE/'postgres-lab.sql').read_bytes()).hexdigest(),
        'resource':resource,'cases':results,'status':'PASS' if exit_code==0 else 'FAIL',
        'limits':['No HTTP, real Edufy schemas, scan/upload authorization, production clients, pooler or load tested',
                  'Only named interleavings tested; no universal concurrency or business correctness proof']}
    (HERE/'postgres-results.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n')
    print(json.dumps({'status':result['status'],'passed':sum(c['passed'] for c in results),'total':len(results),'resource':resource,'failed':[c for c in results if not c['passed']]},ensure_ascii=False))
raise SystemExit(exit_code)

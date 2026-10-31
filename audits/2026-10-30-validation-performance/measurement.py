"""Audit evidence helpers. Canonical suite remains the only test executor."""
from collections import defaultdict
import copy
import hashlib
import json
import math
import os
from pathlib import Path
import re
import subprocess

SCHEMA = 'validation-measurement/v3'
INPUT_SCHEMA = 'validation-inputs/v3'
AUDIT_DIRECTORY = Path('audits/2026-10-30-validation-performance')
SHA256 = re.compile(r'[a-f0-9]{64}\Z')
RUN_ID = re.compile(r'[a-z][a-z0-9_]{0,31}\Z')


def digest(data):
    return hashlib.sha256(data).hexdigest()


def exclusive_json(path, value):
    with Path(path).open('x') as target:
        json.dump(value, target, indent=2)
        target.write('\n')


def validate_tuples(value):
    if not isinstance(value, list) or not 1 <= len(value) <= 16:
        raise ValueError('batch requires 1..16 module tuples')
    for item in value:
        if not isinstance(item, dict) or set(item) - {'service', 'module', 'suite', 'filter'}:
            raise ValueError('unknown tuple field')
        for key, pattern in [('service', r'[a-z][a-z0-9]*'), ('module', r'[A-Z][A-Za-z0-9]*'),
                             ('suite', r'unit|application|integration')]:
            if not isinstance(item.get(key), str) or not re.fullmatch(pattern, item[key]):
                raise ValueError('invalid tuple ' + key)
        if 'filter' in item and (not isinstance(item['filter'], str) or not item['filter']
                                 or '\0' in item['filter'] or len(item['filter'].encode()) > 8192):
            raise ValueError('invalid tuple filter')
    return value


def source_manifest(root, tuples, batch_file):
    """Conservative executable closure, including whole services and declared fixture owners."""
    root = Path(root)
    controls = {root / 'tools/bin/test', root / 'tools/bin/suite', root / 'docker/compose.tools.yaml'}
    controls.update((root / 'tools/bin/lib').glob('*.php'))
    controls.update((root / 'tools/bin/lib').glob('*.sh'))
    controls.update([root / 'tools/composer.json', root / 'tools/composer.lock'])
    controls.update(root / AUDIT_DIRECTORY / name for name in ['benchmark.py', 'measurement.py', 'summarize.py'])
    controls.update([root / 'tools/tests/owner-fixture-apps.php', root / 'tools/tests/workspace-negatives.sh'])
    workload, services, source_roots = set(), {}, set()
    omitted = {'vendor', 'node_modules', 'storage', '.git', '.phpunit.cache', '__pycache__'}

    def tree(directory, target):
        source_roots.add(directory)
        if not directory.is_dir():
            return
        for base, directories, names in os.walk(directory, followlinks=False):
            base = Path(base)
            directories[:] = [name for name in directories if name not in omitted
                              and not (name == 'cache' and base.name == 'bootstrap')]
            if any((base / name).is_symlink() for name in directories):
                raise ValueError('linked source directory in measurement closure')
            for name in names:
                if not name.startswith('.env') and name not in {'auth.json', '.phpunit.result.cache'}:
                    path = base / name
                    if path.is_symlink():
                        raise ValueError('linked source file in measurement closure')
                    target.add(path)

    def read_document(path):
        if path.resolve() != path or path.is_symlink():
            raise ValueError('linked manifest in measurement closure')
        value = json.loads(path.read_text())
        if not isinstance(value, dict):
            raise ValueError('invalid source manifest document')
        workload.add(path)
        return value

    queue = list(dict.fromkeys(item['service'] for item in tuples))
    for service in queue:
        if service in services:
            continue
        if not re.fullmatch(r'[a-z][a-z0-9]*', service):
            raise ValueError('invalid declared fixture owner')
        app = root / 'apps' / service
        manifest = read_document(app / 'service.json')
        modules = manifest.get('modules')
        schema = manifest.get('db', {}).get('schema')
        if manifest.get('id') != service or not isinstance(modules, list) or any(
                not isinstance(module, str) or not re.fullmatch(r'[A-Z][A-Za-z0-9]*', module) for module in modules) \
                or not isinstance(schema, str) or not re.fullmatch(r'[a-z][a-z0-9_]*', schema):
            raise ValueError('invalid service ownership in measurement closure')
        services[service] = {'modules': modules, 'schema': schema}
        read_document(app / 'composer.json')
        lock = read_document(app / 'composer.lock')
        boundaries = [app / 'tests/owner-boundaries.json']
        for module in modules:
            directory = root / 'modules' / service / module
            read_document(directory / 'composer.json')
            tree(directory, workload)
            boundaries.append(directory / 'tests/owner-boundaries.json')
        for name in ['app', 'bootstrap', 'config', 'routes', 'database', 'tests']:
            tree(app / name, workload)
        workload.add(app / 'artisan')
        for path in boundaries:
            if not path.exists():
                continue
            fixture = read_document(path)
            cases = fixture.get('tests', [])
            if not isinstance(cases, list):
                raise ValueError('invalid owner fixture declaration')
            for case in [fixture, *cases]:
                if not isinstance(case, dict):
                    raise ValueError('invalid owner fixture case')
                for field in ['owners', 'runtime_apps']:
                    owners = case.get(field, [])
                    if not isinstance(owners, list) or any(not isinstance(owner, str) for owner in owners):
                        raise ValueError('invalid owner fixture closure')
                    queue.extend(owner for owner in owners if owner not in services)
        for field in ['packages', 'packages-dev']:
            packages = lock.get(field, [])
            if not isinstance(packages, list):
                raise ValueError('invalid locked dependency closure')
            for package in packages:
                if not isinstance(package, dict):
                    raise ValueError('invalid locked dependency')
                dist = package.get('dist', {})
                if not isinstance(dist, dict):
                    raise ValueError('invalid locked source')
                if dist.get('type') == 'path':
                    url = dist.get('url')
                    if not isinstance(url, str) or not url:
                        raise ValueError('missing locked path source')
                    source = (app / url).resolve()
                    if not source.is_relative_to(root) or not source.is_dir():
                        raise ValueError('locked source unavailable inside measurement workspace')
                    tree(source, workload)
    tree(root / 'packages', workload)
    tree(root / 'contracts', workload)
    tree(root / 'tools/testing', controls)
    tree(root / 'architecture/manifests', workload)
    workload.add(root / 'architecture/ledger/test-migration.json')

    def files(paths):
        result = {}
        for path in sorted(paths):
            label = path.relative_to(root).as_posix()
            if path.is_symlink() or path.exists() and path.resolve() != path:
                raise ValueError('linked input in measurement closure')
            if path.is_file():
                result[label] = digest(path.read_bytes())
            else:
                result[label] = 'missing'
        return {'sha256': digest(json.dumps(result, sort_keys=True).encode()), 'files': result}

    return {'schema': INPUT_SCHEMA, 'harness': files(controls), 'workload': files(workload),
            'services': dict(sorted(services.items())), 'source_roots': sorted(path.relative_to(root).as_posix() for path in source_roots),
            'tuples': copy.deepcopy(tuples),
            'tuple_file_sha256': digest(Path(batch_file).read_bytes()) if batch_file else None}


def runtime_identity(root, env, with_database):
    """Only image references/IDs and effective UID/GID leave the subprocess boundary."""
    identity = {'uid': env.get('EDUFY_TOOLS_UID'), 'gid': env.get('EDUFY_TOOLS_GID'), 'images': {}}
    if any(not isinstance(identity[key], str) or not re.fullmatch(r'[0-9]+', identity[key]) for key in ['uid', 'gid']):
        raise ValueError('invalid tools UID/GID')

    def query(command):
        result = subprocess.run(command, cwd=root, env=env, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                                check=False, text=True, timeout=5)
        if result.returncode != 0:
            raise ValueError('runtime image identity unavailable')
        return result.stdout

    try:
        # The config can contain credentials; retain only image references, never its full output.
        configuration = json.loads(query(['docker', 'compose', '-f', 'docker/compose.tools.yaml', '--profile', 'db',
                                          'config', '--format', 'json']))
        if configuration['services']['tools'].get('user') != identity['uid'] + ':' + identity['gid']:
            raise ValueError('resolved Compose tools user differs from recorded UID/GID')
        for service in ['tools', *(['pgsql'] if with_database else [])]:
            reference = configuration['services'][service]['image']
            image_id = query(['docker', 'image', 'inspect', '--format', '{{.Id}}', reference]).strip()
            if not isinstance(reference, str) or not re.fullmatch(r'sha256:[a-f0-9]{64}', image_id):
                raise ValueError('invalid runtime image identity')
            identity['images'][service] = {'reference': reference, 'id': image_id}
    except (OSError, KeyError, TypeError, json.JSONDecodeError, subprocess.TimeoutExpired) as error:
        raise ValueError('runtime image identity unavailable') from error
    return identity


def timing_report(path):
    errors, starts, ends = [], {}, {}
    try:
        lines = Path(path).read_text().splitlines()
    except OSError:
        return {'errors': ['missing timing evidence'], 'spans_inclusive_s': {}, 'incomplete_spans': [], 'run_ids': []}
    if not lines:
        errors.append('empty timing evidence')
    for index, line in enumerate(lines, 1):
        try:
            event = json.loads(line)
        except (ValueError, TypeError):
            errors.append(f'malformed timing row {index}')
            continue
        if not isinstance(event, dict) or event.get('event') not in {'start', 'end'} or not isinstance(event.get('id'), str) \
                or type(event.get('mono_ns')) is not int or event['mono_ns'] < 0:
            errors.append(f'invalid timing row {index}')
            continue
        target = starts if event['event'] == 'start' else ends
        if event['id'] in target:
            errors.append('duplicate timing ' + event['event'] + ': ' + event['id'])
        target[event['id']] = event
    groups = defaultdict(list)
    for key, start in starts.items():
        end = ends.get(key)
        if not isinstance(start.get('name'), str):
            errors.append('missing span name: ' + key)
            continue
        if end is None:
            continue
        if end['mono_ns'] < start['mono_ns']:
            errors.append('negative span: ' + key)
        else:
            groups[start['name']].append((end['mono_ns'] - start['mono_ns']) / 1e9)
        if type(end.get('exit')) is not int or end['exit'] != 0 or end.get('outcome') != 'completed':
            errors.append('failed span: ' + key)
        parent = start.get('parent')
        if parent:
            if parent not in starts or parent not in ends:
                errors.append('missing parent span: ' + key)
            elif starts[parent]['mono_ns'] > start['mono_ns'] or ends[parent]['mono_ns'] < end['mono_ns']:
                errors.append('span outside parent: ' + key)
    incomplete = [start.get('name', key) for key, start in starts.items() if key not in ends]
    if incomplete:
        errors.append('incomplete timing spans')
    if ends.keys() - starts.keys():
        errors.append('timing ends without starts')
    return {'errors': errors, 'spans_inclusive_s': {name: {'count': len(values), 'total': sum(values)}
                                                 for name, values in groups.items()},
            'incomplete_spans': incomplete,
            'run_ids': list(dict.fromkeys(row['run_id'] for row in starts.values()
                                         if row.get('name') == 'suite' and isinstance(row.get('run_id'), str)))}


class ResultCapture:
    """Copy each canonical result as soon as it appears; ignored storage is not a report dependency."""
    def __init__(self, root, timing, artifacts):
        self.root, self.timing, self.artifacts = Path(root), Path(timing), Path(artifacts)
        self.records = {}
        self.errors = []

    def poll(self):
        if not self.timing.exists():
            return
        run_ids = []
        for line in self.timing.read_text().splitlines():
            try:
                event = json.loads(line)
                if event.get('event') == 'start' and event.get('name') == 'suite' and isinstance(event.get('run_id'), str):
                    run_ids.append(event['run_id'])
            except (ValueError, AttributeError):
                continue  # The active writer may not have finished its final line yet.
        for suite_order, run_id in enumerate(dict.fromkeys(run_ids)):
            if not re.fullmatch(r'[A-Za-z0-9_-]+', run_id):
                self.errors.append('invalid suite run ID')
                continue
            directory = self.root / 'storage/hybrid/suite'
            paths = [directory / (run_id + '.json'), *sorted((directory / run_id).glob('tuple-*.json'),
                     key=lambda path: int(path.stem.split('-')[-1]) if path.stem.split('-')[-1].isdigit() else 0),
                     directory / run_id / 'batch.json']
            for path in paths:
                if not path.is_file():
                    continue
                try:
                    raw = path.read_bytes()
                    value = json.loads(raw)
                except (OSError, ValueError):
                    continue
                batch = path.name == 'batch.json'
                if not isinstance(value, dict) or batch and value.get('status') == 'running':
                    continue
                source = path.relative_to(self.root).as_posix()
                checksum = digest(raw)
                if source in self.records:
                    if self.records[source]['sha256'] != checksum:
                        self.errors.append('canonical result mutated after capture: ' + source)
                    continue
                destination = self.artifacts / (f'{len(self.records):03d}-' + path.name)
                with destination.open('xb') as target:
                    target.write(raw)
                self.records[source] = {'source': source, 'path': destination.name, 'sha256': checksum,
                                        'kind': 'batch' if batch else 'tuple', 'suite_order': suite_order,
                                        'tuple_index': int(path.stem.split('-')[-1]) if path.stem.startswith('tuple-') else 0}


def stable_result(result):
    result = copy.deepcopy(result)
    result.pop('run_id', None)
    trace = result.get('trace', {})
    for key in ['window', 'storage']:
        trace.pop(key, None)
    database = trace.get('database', {})
    if isinstance(database.get('endpoint'), str):
        # Only the run-owned DB name is volatile; preserve the connection host/port.
        database['endpoint'] = database['endpoint'].rsplit('/', 1)[0] + '/<run-owned-test-database>'
    application = trace.get('application') or {}
    if isinstance(application.get('database'), dict):
        application['database'].pop('database', None)
    for key in ['storage', 'run_id']:
        application.pop(key, None)
    return result


def result_errors(result, expected):
    errors = []
    if not isinstance(result, dict):
        return ['canonical result is not an object']
    for field, value in [('kind', 'module'), ('service', expected['service']), ('target', expected['module']),
                         ('suite', expected['suite']), ('status', 'passed'), ('exit', 0), ('runner_exit', 0),
                         ('failed', 0), ('errors', 0), ('skipped', 0)]:
        if result.get(field) != value or value == 0 and type(result.get(field)) is not int:
            errors.append('canonical result mismatch: ' + field)
    tests = result.get('tests')
    if type(tests) is not int or tests <= 0 or type(result.get('passed')) is not int or result.get('passed') != tests:
        errors.append('canonical result has zero/incomplete tests')
    if type(result.get('assertions')) is not int or result['assertions'] <= 0:
        errors.append('canonical result has no assertions')
    if not isinstance(result.get('test_ids_sha256'), str) or not SHA256.fullmatch(result['test_ids_sha256']) \
            or result['test_ids_sha256'] == digest(b'[]'):
        errors.append('canonical result lacks test IDs/datasets digest')
    run = result.get('run_id')
    if not isinstance(run, str) or not RUN_ID.fullmatch(run):
        errors.append('invalid guarded run ID')
    if not isinstance(result.get('closure'), list) or expected['module'] not in result['closure'] \
            or any(not isinstance(value, str) or not re.fullmatch(r'[A-Z][A-Za-z0-9]*', value) for value in result['closure']):
        errors.append('missing/invalid module closure')
    provider_file = f"apps/{expected['service']}/bootstrap/providers.php"
    providers = result.get('providers')
    if expected['suite'] == 'integration':
        if providers != provider_file:
            errors.append('integration provider provenance mismatch')
    elif not string_list(providers, nonempty=True):
        errors.append('missing declared providers')
    if type(result.get('discovered')) is not int or result['discovered'] <= 0 or not isinstance(result.get('files'), dict) \
            or not result['files'] or not isinstance(result.get('messages'), list):
        errors.append('incomplete discovery/assertion provenance')
    trace = result.get('trace')
    if not isinstance(trace, dict):
        return errors + ['complete canonical trace is required']
    window = trace.get('window')
    if not isinstance(window, dict) or set(window) != {'started', 'finished'} or any(
            type(window.get(key)) not in (int, float) or not math.isfinite(window[key]) or window[key] <= 0
            for key in ['started', 'finished']) or window['finished'] < window['started']:
        errors.append('invalid canonical run window')
    if not isinstance(trace.get('revision'), str) or not re.fullmatch(r'[a-f0-9]{40}', trace['revision']):
        errors.append('concrete canonical revision is required')
    inputs = trace.get('inputs')
    if not isinstance(inputs, dict) or not isinstance(inputs.get('sha256'), str) or not SHA256.fullmatch(inputs['sha256']) \
            or type(inputs.get('files')) is not int or inputs['files'] <= 0 or not string_list(inputs.get('dirs'), nonempty=True) \
            or not {f"apps/{expected['service']}", f"modules/{expected['service']}/{expected['module']}", 'packages'} <= set(inputs['dirs']):
        errors.append('incomplete canonical input digest')
    storage = f"apps/{expected['service']}/storage/framework/testing/runs/{run}"
    if trace.get('storage') != storage:
        errors.append('run storage does not belong to guarded run ID')
    if not isinstance(trace.get('fake_drivers'), dict) or not trace['fake_drivers'] \
            or any(value != 'fake' for value in trace['fake_drivers'].values()) or not isinstance(trace.get('contracts'), str):
        errors.append('missing fake-driver/contract provenance')
    application = trace.get('application')
    if 'application' not in trace:
        errors.append('application observation is missing')
    pgsql = expected['suite'] != 'unit'
    if pgsql or application is not None:
        if not isinstance(application, dict) or application.get('service') != expected['service'] \
                or application.get('composition') != ('whole application' if expected['suite'] == 'integration' else 'narrowed') \
                or not string_list(application.get('providers'), nonempty=True) or not isinstance(application.get('drivers'), dict) \
                or not {'cache', 'queue', 'session', 'mail', 'filesystem'} <= application['drivers'].keys():
            errors.append('missing/invalid actual application composition')
    database_name = f'edufy_{run}_test'
    if not pgsql:
        if 'database' in trace:
            errors.append('unit contour unexpectedly has PostgreSQL trace')
        if isinstance(application, dict):
            db = application.get('database')
            if not isinstance(db, dict) or db.get('database') != database_name or db.get('host') != '127.0.0.1' or str(db.get('port')) != '1':
                errors.append('unit application database is not disabled/run-owned')
        return errors
    database = trace.get('database')
    schema = expected.get('schema')
    if not isinstance(schema, str) or not re.fullmatch(r'[a-z][a-z0-9_]*', schema):
        errors.append('expected owner schema is missing from input manifest')
    if not isinstance(database, dict) or 'error' in database or database.get('endpoint') != 'pgsql:5432/' + database_name \
            or database.get('login') != 'edufy_baseline' or database.get('schema') != schema:
        return errors + ['missing/invalid guarded PostgreSQL schema/login/endpoint trace']
    schemas = database.get('schemas_with_tables')
    if not string_list(schemas) or schemas != sorted(set(schemas)):
        errors.append('missing/invalid observed database schemas')
    migrations = database.get('migrations')
    if not isinstance(migrations, dict) or type(migrations.get('count')) is not int or migrations['count'] < 0 \
            or not string_list(migrations.get('names')) or len(migrations['names']) != migrations['count'] \
            or migrations.get('sha256') != digest('\n'.join(migrations['names']).encode()):
        errors.append('missing/incomplete migration trace')
    app_db = application.get('database') if isinstance(application, dict) else None
    if not isinstance(app_db, dict) or app_db.get('database') != database_name or app_db.get('host') != 'pgsql' \
            or str(app_db.get('port')) != '5432' or app_db.get('username') != database['login'] or app_db.get('search_path') != schema:
        errors.append('application database does not match guarded schema/login/endpoint')
    return errors


def string_list(value, nonempty=False):
    return isinstance(value, list) and (bool(value) or not nonempty) and all(isinstance(item, str) and item for item in value)


def identity_errors(identity, with_database):
    if not isinstance(identity, dict) or set(identity) != {'uid', 'gid', 'images'} \
            or any(not isinstance(identity.get(key), str) or not re.fullmatch(r'[0-9]+', identity[key]) for key in ['uid', 'gid']):
        return ['missing/invalid effective runtime identity']
    images = identity.get('images')
    expected = {'tools', *({'pgsql'} if with_database else set())}
    if not isinstance(images, dict) or images.keys() != expected:
        return ['required tools/PG image identity is missing']
    for image in images.values():
        if not isinstance(image, dict) or not isinstance(image.get('reference'), str) or not image['reference'] \
                or not isinstance(image.get('id'), str) or not re.fullmatch(r'sha256:[a-f0-9]{64}', image['id']):
            return ['invalid actual image ID']
    return []


def resources(result):
    trace = result.get('trace') if isinstance(result.get('trace'), dict) else {}
    database = trace.get('database') if isinstance(trace.get('database'), dict) else {}
    return {'run_id': result.get('run_id'), 'storage': trace.get('storage'), 'endpoint': database.get('endpoint')}

#!/usr/bin/env python3
"""Native primary controller; candidate receipts never confer launch authority.

The external release revision and startup allowlist remain intentionally empty
until independent review of the actual values and common build-subject hook.
Only the fixed candidate catalog can currently be exercised for review.
"""
import argparse
from dataclasses import dataclass
import json
import os
from pathlib import Path
import re
import subprocess
import tarfile
import uuid

import artifacts as a

ROOT = a.ROOT
SOURCE_REVISION = '8f5a6e22fe289976da6ed5d589db5a8cce4fa0f8'
INPUT_REVISION = 'b8ad741f41cf9b648ca96dab173e642fa45d553b'
CATALOG_PATH = 'architecture/manifests/launches.json'
SCHEMA_PATH = 'scripts/hybrid/launches.schema.json'
AUDIT_PATH = 'architecture/authority/php-cli-startup-v1.json'
# No owner/caller flag, candidate file, or serialized evidence fills these pins.
LAUNCH_AUTHORITY_REVISION = None
REVIEWED_STARTUPS = frozenset()
CANDIDATE_CATALOG_SHA256 = 'dea74224672eb7a0069e90b7427187f96de2e436ee907576cbcae09cace8fede'
CANDIDATE_AUDIT_SHA256 = '84f4d5c03dd23098f470e34dc681d09eca1ccb8f3f14f5c265d2264f9aeb117c'
CANDIDATE_SCHEMA_SHA256 = 'b3be1efd9535a774c135c26d41e8cd63e23f874cb3690e8dffa44de8e01f5ac4'
OWNED = ROOT / 'storage/hybrid/primary-launch-implementation'
_SEAL = object()
_EPOCH = uuid.uuid4().hex
_SUBJECTS = {}
_SPECS = {}
_ACTUALS = {}

def _schema(value, schema, path='catalog'):
    """Enforce the checked-in exact schema without another runtime dependency."""
    types = {'object': dict, 'array': list, 'string': str, 'integer': int, 'boolean': bool, 'null': type(None)}
    if 'anyOf' in schema:
        for choice in schema['anyOf']:
            try:
                _schema(value, choice, path)
                return
            except ValueError:
                pass
        raise ValueError('LA_SCHEMA: ' + path)
    if 'type' in schema:
        names = schema['type'] if isinstance(schema['type'], list) else [schema['type']]
        a.require(any(type(value) is types[n] for n in names), 'LA_SCHEMA_TYPE: ' + path)
    if 'const' in schema:
        a.require(type(value) is type(schema['const']) and value == schema['const'], 'LA_SCHEMA_CONST: ' + path)
    if 'enum' in schema:
        a.require(value in schema['enum'], 'LA_SCHEMA_ENUM: ' + path)
    if isinstance(value, str):
        a.require(len(value) >= schema.get('minLength', 0), 'LA_SCHEMA_STRING: ' + path)
        if 'pattern' in schema:
            a.require(re.fullmatch(schema['pattern'], value) is not None, 'LA_SCHEMA_PATTERN: ' + path)
    if isinstance(value, list):
        a.require(len(value) >= schema.get('minItems', 0), 'LA_SCHEMA_ARRAY: ' + path)
        if schema.get('uniqueItems'):
            a.require(len({a.canonical(x) for x in value}) == len(value), 'LA_SCHEMA_UNIQUE: ' + path)
        for index, child in enumerate(value):
            _schema(child, schema['items'], path + '/' + str(index))
    if isinstance(value, dict):
        a.require(set(schema.get('required', [])) <= set(value), 'LA_SCHEMA_REQUIRED: ' + path)
        properties = schema.get('properties', {})
        for key, child in value.items():
            a.require(isinstance(key, str), 'LA_SCHEMA_KEY: ' + path)
            if 'propertyNames' in schema:
                _schema(key, schema['propertyNames'], path + '/key')
            if key in properties:
                _schema(child, properties[key], path + '/' + key)
            else:
                extra = schema.get('additionalProperties', True)
                a.require(extra is not False, 'LA_SCHEMA_EXTRA: ' + path + '/' + key)
                if isinstance(extra, dict):
                    _schema(child, extra, path + '/' + key)

@dataclass(frozen=True)
class _Subject:
    root: Path
    data: bytes
    inventory: bytes
    classmap: bytes
    receipt: bytes
    seal: object
    epoch: str

@dataclass(frozen=True)
class _LaunchSpec:
    subject: _Subject
    runtime: str
    role: str
    variant: str
    launch: bytes
    startup: bytes
    audit: bytes
    authority_revision: str | None
    review_pending: bool
    controller_sha256: str
    seal: object
    epoch: str

@dataclass(frozen=True)
class _ActualLaunch:
    spec: _LaunchSpec
    evidence: bytes
    seal: object
    epoch: str

def _current(value, registry, kind):
    a.require(type(value) is kind and registry.get(id(value)) is value
              and value.seal is _SEAL and value.epoch == _EPOCH, 'LA_FOREIGN_OR_STALE_OBJECT')

def validate_state(stdout, collector_path):
    a.require(isinstance(stdout, bytes) and stdout.endswith(b'\n'), 'LA_STATE_BYTES')
    try:
        state = json.loads(stdout)
    except (UnicodeDecodeError, json.JSONDecodeError) as error:
        raise ValueError('LA_STATE_JSON') from error
    expected = {'schema_version', 'php_version', 'sapi', 'ini', 'included_files', 'user_functions',
                'user_classes', 'autoloaders', 'wrappers', 'extensions', 'composer_files_guard'}
    a.require(type(state) is dict and set(state) == expected, 'LA_STATE_FIELDS')
    a.require(type(state['schema_version']) is int and state['schema_version'] == 1
              and type(state['autoloaders']) is int and state['autoloaders'] == 0
              and type(state['php_version']) is str and state['sapi'] == 'cli', 'LA_STATE_TYPES')
    for key in ('included_files', 'user_functions', 'user_classes', 'wrappers', 'extensions'):
        a.require(type(state[key]) is list and all(type(item) is str for item in state[key])
                  and len(state[key]) == len(set(state[key])), 'LA_STATE_LIST')
    a.require(state['included_files'] == [collector_path] and state['user_functions'] == []
              and state['user_classes'] == [], 'LA_STATE_USER_CODE')
    a.require(type(state['ini']) is dict and state['ini'] == {
        'auto_prepend_file': '', 'auto_append_file': '', 'opcache.preload': '', 'opcache.enable_cli': '0',
        'opcache.file_cache': '', 'zend.multibyte': 'Off', 'zend.script_encoding': '', 'disable_functions': ''}, 'LA_STATE_INI')
    guard = state['composer_files_guard']
    a.require(type(guard) is dict and set(guard) == {'present', 'type'} and guard['present'] is False
              and guard['type'] is None, 'LA_STATE_COMPOSER_GUARD')
    # Require one complete response; a prefix/trailer/duplicate-key JSON is not evidence.
    encoded = json.dumps(state, ensure_ascii=False, separators=(',', ':')).encode() + b'\n'
    a.require(encoded == stdout, 'LA_STATE_COMPLETE_STDOUT')
    canonical_state = {key: value for key, value in state.items() if key != 'included_files'}
    for key in ('wrappers', 'extensions'):
        canonical_state[key] = sorted(canonical_state[key])
    return canonical_state

def _spec_sha256(spec):
    return a.digest(a.canonical({'launch': json.loads(spec.launch), 'startup': json.loads(spec.startup),
        'audit_sha256': a.digest(spec.audit), 'subject_sha256': a.digest(spec.subject.data),
        'source_revision': SOURCE_REVISION, 'input_revision': INPUT_REVISION, 'runtime': spec.runtime,
        'role': spec.role, 'variant': spec.variant, 'authority_revision': spec.authority_revision,
        'controller_sha256': spec.controller_sha256}))

def _candidate_subject(root):
    """Review-only provenance replay; does not substitute for the held common API."""
    root = a.local(root)
    a.require(root.is_relative_to(OWNED) and root != OWNED, 'LA_OUTPUT_SCOPE')
    receipt = a.read_json(root / 'artifact.json')
    a.require(receipt['revision'] == INPUT_REVISION and receipt['runtime'] == 'learning', 'LA_SOURCE_REVISION')
    a.require(receipt['schema_version'] == 0 and receipt['source_gate_state'] == 'quarantined', 'LA_CANDIDATE_QUARANTINE')
    a.verify(root, None, 'target', _candidate=True, _closure=False)
    manifests = {name: a.document(INPUT_REVISION, name) for name in a.INPUT_MANIFESTS}
    for name, document in manifests.items():
        a.require(receipt['input_manifest_sha256'][name] == a.digest(a.canonical(a.build_projection(name, document))),
                  'LA_INPUT_MANIFEST_DRIFT: ' + name)
    source = manifests['artifacts']['profiles'][receipt['runtime']]
    a.require(a.read_json(root / 'runtime/source.json') == source, 'LA_SOURCE_MANIFEST')
    a.require(a.read_json(root / 'runtime/composition.json') == a.selected_composition(manifests['composition'], receipt['runtime']),
              'LA_PROCESS_COMPOSITION')
    expected_contracts = {'schema_version': 1, 'contracts': [c for c in a.contracts_entries(manifests['contracts'])
                                                           if receipt['runtime'] in c['consumers']]}
    a.require(a.read_json(root / 'runtime/contracts.json') == expected_contracts, 'LA_CONTRACT_PROVENANCE')
    for record in source['source_files']:
        for revision in (SOURCE_REVISION, INPUT_REVISION):
            a.require(a.digest(a.committed(revision, record['path'])) == record['sha256'], 'LA_COMMITTED_SOURCE: ' + record['path'])
        a.require(a.digest((root / a.safe_relative(record['path'])).read_bytes()) == record['sha256'], 'LA_SOURCE_BYTES')
    a.require(receipt['root_lock_sha256'] == a.digest(a.committed(INPUT_REVISION, 'composer.lock')), 'LA_ROOT_LOCK')
    packages = a.read_json(root / 'runtime/packages.json')['packages']
    pinned = manifests['artifacts']['package_inputs']
    for name, package in packages.items():
        a.require({key: package[key] for key in ('record_sha256', 'tree_sha256')} == pinned['packages'][name], 'LA_PACKAGE_PROVENANCE')
    inspection = a.invoke_projection('inspect', root / 'artifact.json', root, None, 'target')
    data = {key: receipt[key] for key in ('root_lock_sha256', 'projected_lock_sha256', 'packages_sha256', 'autoload_sha256')}
    data.update(source_manifest_sha256=receipt['source_sha256'], classmap_sha256=a.digest(a.canonical(inspection['classmap'])))
    value = _Subject(root, a.canonical(data), a.canonical(a.file_inventory(root)), a.canonical(inspection['classmap']),
                     a.canonical(receipt), _SEAL, _EPOCH)
    _SUBJECTS[id(value)] = value
    return value

def _catalog(candidate):
    if candidate:
        pins = [(CATALOG_PATH, CANDIDATE_CATALOG_SHA256), (AUDIT_PATH, CANDIDATE_AUDIT_SHA256), (SCHEMA_PATH, CANDIDATE_SCHEMA_SHA256)]
        for path, expected in pins:
            a.require(a.digest(a.local(path).read_bytes()) == expected, 'LA_CANDIDATE_PIN_DRIFT: ' + path)
        catalog = a.read_json(ROOT / CATALOG_PATH)
        audit = (ROOT / AUDIT_PATH).read_bytes()
        schema = a.read_json(ROOT / SCHEMA_PATH)
    else:
        a.require(LAUNCH_AUTHORITY_REVISION is not None, 'LA_1_INDEPENDENT_REVIEW_PENDING')
        catalog = json.loads(a.committed(LAUNCH_AUTHORITY_REVISION, CATALOG_PATH))
        audit = a.committed(LAUNCH_AUTHORITY_REVISION, AUDIT_PATH)
        schema = json.loads(a.committed(LAUNCH_AUTHORITY_REVISION, SCHEMA_PATH))
    _schema(catalog, schema)
    return catalog, audit

def _derive(subject, runtime, role, variant, candidate):
    _current(subject, _SUBJECTS, _Subject)
    catalog, audit_bytes = _catalog(candidate)
    a.require(runtime == 'learning' and role == 'console' and variant == 'cold', 'LA_CONTEXT_MISSING')
    definition = catalog['subjects'].get(SOURCE_REVISION, {}).get(runtime)
    a.require(definition is not None and role in definition['profiles'] and variant in definition['profiles'][role], 'LA_CONTEXT_MISSING')
    a.require({k: v for k, v in definition.items() if k != 'profiles'} == json.loads(subject.data), 'LA_SUBJECT_DRIFT')
    launch = definition['profiles'][role][variant]
    startup = catalog['startup_profiles'][launch['startup_profile']]
    audit = json.loads(audit_bytes)
    a.require(startup['audit'] == {'path': AUDIT_PATH, 'sha256': a.digest(audit_bytes)}, 'LA_AUDIT_PIN')
    a.require(audit['image_digest'] == startup['image_digest'] and audit['executable_sha256'] == startup['executable_sha256'], 'LA_NATIVE_BINDING')
    a.require(startup['ini_files'] == audit['ini_files'] and startup['extensions'] == audit['extensions']
              and startup['initial_state_sha256'] == a.digest(a.canonical(audit['initial_state']))
              and startup['wrappers'] == audit['initial_state']['wrappers'], 'LA_NATIVE_STARTUP_BINDING')
    a.require(audit['image_native_hash_inspection']['observed'] == audit['native_bytes']
              and audit['image_native_hash_inspection']['exit'] == 0, 'LA_IMAGE_NATIVE_BYTE_AUDIT')
    a.require(set(startup['ini_files']) == set(startup['ini_selection']['scanned_files'])
              and startup['ini_selection']['loaded_file'] is None, 'LA_NATIVE_INI_SELECTION')
    a.require(audit['collector_sha256'] == a.digest((ROOT / 'scripts/hybrid/source-load-state.php').read_bytes()), 'LA_COLLECTOR_DRIFT')
    if not candidate:
        a.require((a.digest(a.canonical(startup)), a.digest(audit_bytes)) in REVIEWED_STARTUPS, 'LA_2_INDEPENDENT_REVIEW_PENDING')
        a.require(audit['status'] == 'independently_accepted', 'LA_2_INDEPENDENT_REVIEW_PENDING')
    receipt = json.loads(subject.receipt)
    a.require(launch['primary'] == {'path': 'artisan', 'sha256': receipt['files']['artisan']}, 'LA_PRIMARY')
    a.require(launch['argv'] == ['/app/artisan', 'list', '--raw'] and launch['cwd'] == '/app', 'LA_NATIVE_ARGV_CWD')
    a.require(startup['executable'] == '/usr/local/bin/php' and startup['sapi'] == 'cli', 'LA_NATIVE_EXECUTABLE')
    a.require(launch['environment'] == audit['environment'], 'LA_ENVIRONMENT')
    a.require(not {'PHPRC', 'PHP_INI_SCAN_DIR', 'LD_PRELOAD', 'LD_LIBRARY_PATH'} & set(launch['environment']), 'LA_STARTUP_ENVIRONMENT')
    a.require(launch['environment']['APP_RUNTIME'] == runtime and launch['environment']['APP_PROCESS'] == role, 'LA_ENVIRONMENT_ROLE')
    a.require(launch['filesystem']['read_only'] is True and launch['filesystem']['source_free_base_digest'] == startup['image_digest'], 'LA_FILESYSTEM')
    a.require(a.tree_sha256(subject.root) == launch['filesystem']['owner_tree_sha256'], 'LA_OWNER_TREE')
    expected_identity = {'runtime': runtime, 'process': role, 'revision': INPUT_REVISION,
                         'composition_sha256': receipt['process_composition_sha256'][role], 'packages_sha256': receipt['packages_sha256']}
    a.require(launch['cache'] == {'mode': 'cold', 'identity': expected_identity, 'files': {}}, 'LA_CACHE_IDENTITY')
    a.require(not any(p.startswith(('bootstrap/cache/', 'storage/runtimes/')) for p in receipt['files']), 'LA_COLD_CACHE')
    value = _LaunchSpec(subject, runtime, role, variant, a.canonical(launch), a.canonical(startup), audit_bytes,
                        None if candidate else LAUNCH_AUTHORITY_REVISION, candidate,
                        a.digest(Path(__file__).read_bytes()), _SEAL, _EPOCH)
    _SPECS[id(value)] = value
    return value

def _derive_launch(subject, runtime, role, variant):
    return _derive(subject, runtime, role, variant, False)

def _derive_candidate_launch(root, runtime='learning', role='console', variant='cold'):
    # Fixed common candidate files and Git inputs; never accept a caller catalog.
    return _derive(_candidate_subject(root), runtime, role, variant, True)

def _docker(*args):
    return subprocess.run(['docker', *args], capture_output=True, check=True, timeout=120)

def _validate_config(config, spec):
    launch, startup = json.loads(spec.launch), json.loads(spec.startup)
    expected_mount = {'Type': 'bind', 'Source': str(spec.subject.root), 'Destination': '/app', 'Mode': '', 'RW': False, 'Propagation': 'rprivate'}
    a.require(config['Image'] == startup['image_digest'], 'LA_IMAGE_DRIFT')
    a.require(config['Path'] == startup['executable'] and config['Args'] == launch['argv'], 'LA_EXECUTABLE_ARGV_DRIFT')
    actual = config['Config']
    a.require(actual['Entrypoint'] == [startup['executable']] and actual['Cmd'] == launch['argv']
              and actual['WorkingDir'] == launch['cwd'], 'LA_CONFIG_DRIFT')
    a.require(actual['User'] == f'{os.getuid()}:{os.getgid()}' and actual['Hostname'] == 'edufy-primary', 'LA_USER_HOSTNAME')
    environment = actual['Env']
    a.require(len(environment) == len(launch['environment']) and dict(v.split('=', 1) for v in environment) == launch['environment'], 'LA_ENVIRONMENT_DRIFT')
    host = config['HostConfig']
    a.require(host['ReadonlyRootfs'] is True and host['NetworkMode'] == 'none' and not host['PortBindings']
              and not host['Privileged'] and not host['PublishAllPorts'] and not host['Binds']
              and not host.get('Tmpfs') and not host['Devices'] and not host['VolumesFrom'], 'LA_UNSAFE_CONTAINER')
    a.require(host['CapDrop'] == ['ALL'] and host['SecurityOpt'] == ['no-new-privileges'], 'LA_NATIVE_SECURITY')
    a.require(actual['Healthcheck']['Test'] == ['NONE'] and not actual['Tty'] and not actual['OpenStdin'], 'LA_SECONDARY_STARTUP')
    a.require(config['Mounts'] == [expected_mount], 'LA_MOUNT_DRIFT')

def _native_before_start(container, spec, output):
    """Non-PHP raw filesystem inspection of the exact unstarted primary container."""
    audit = json.loads(spec.audit)
    expected = audit['native_bytes']
    observed, components, application = {}, {}, []
    process = subprocess.Popen(['docker', 'export', container], stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    try:
        archive = tarfile.open(fileobj=process.stdout, mode='r|')
        for item in archive:
            path = '/' + item.name.removeprefix('./')
            components[path] = item.type.decode()
            if '/Modules/' in path or path.startswith(('/app/', '/var/www/html/')):
                application.append({'path': path, 'type': item.type.decode(), 'linkname': item.linkname})
            if path in expected:
                a.require(item.isfile(), 'LA_NATIVE_SYMLINK_OR_TYPE: ' + path)
                observed[path] = a.digest(archive.extractfile(item).read())
        a.require(process.wait(timeout=120) == 0, 'LA_NATIVE_EXPORT')
    finally:
        if process.poll() is None:
            process.kill()
            process.wait()
        process.stdout.close()
        process.stderr.close()
    _validate_native_bytes(observed, expected, components, application)
    a.write_json(output / 'native-before-start.json', {'container_id': container, 'files': observed,
                                                     'source_free_application_paths': application, 'inspection': 'docker export, no PHP execution'})

def _validate_native_bytes(observed, expected, components, application):
    a.require(observed == expected, 'LA_NATIVE_BYTES_DRIFT')
    for path in expected:
        for parent in Path(path).parents:
            if str(parent) != '/':
                a.require(components.get(str(parent)) == '5', 'LA_NATIVE_PATH_COMPONENT')
    a.require(all(p['type'] == '5' and '/Modules/' not in p['path'] for p in application), 'LA_FOREIGN_IMAGE_SOURCE')

def execute_primary(spec, owned_output):
    _current(spec, _SPECS, _LaunchSpec)
    _current(spec.subject, _SUBJECTS, _Subject)
    a.require(spec.controller_sha256 == a.digest(Path(__file__).read_bytes()), 'LA_CONTROLLER_DRIFT')
    _catalog(spec.review_pending)
    output = a.local(owned_output, exists=False)
    a.require(output.is_relative_to(OWNED) and output != OWNED and not output.exists(), 'LA_OUTPUT_SCOPE')
    output.mkdir(parents=True)
    launch, startup = json.loads(spec.launch), json.loads(spec.startup)
    before = a.file_inventory(spec.subject.root)
    a.require(a.canonical(before) == spec.subject.inventory, 'LA_SOURCE_BEFORE_DRIFT')
    argv = ['docker', 'create', '--pull', 'never', '--read-only', '--network', 'none', '--no-healthcheck',
            '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--user', f'{os.getuid()}:{os.getgid()}',
            '--hostname', 'edufy-primary', '--workdir', launch['cwd'], '--entrypoint', startup['executable'],
            '--mount', 'type=bind,src=' + str(spec.subject.root) + ',dst=/app,readonly']
    for key, value in sorted(launch['environment'].items()):
        argv.extend(['--env', key + '=' + value])
    argv.extend([startup['image_digest'], *launch['argv']])
    image = json.loads(_docker('image', 'inspect', startup['image_digest']).stdout)[0]
    a.require(image['Id'] == startup['image_digest'] and not image['Config'].get('Volumes'), 'LA_IMAGE_BINDING')
    container = subprocess.run(argv, capture_output=True, check=True, timeout=120).stdout.decode().strip()
    a.require(re.fullmatch('[0-9a-f]{64}', container), 'LA_OWNED_CONTAINER')
    a.write_json(output / 'control.json', {'create_argv': argv, 'container_id': container,
                                          'authority': 'independent_review_pending' if spec.review_pending else 'committed_reviewed'})
    try:
        config = json.loads(_docker('inspect', container).stdout)[0]
        a.write_json(output / 'before-inspect.json', config)
        _validate_config(config, spec)
        a.require(config['State']['Status'] == 'created' and not config['State']['Running'], 'LA_NOT_FRESH')
        _native_before_start(container, spec, output)
        a.require(a.file_inventory(spec.subject.root) == before, 'LA_PRESTART_SOURCE_DRIFT')
        run = subprocess.run(['docker', 'start', '--attach', container], capture_output=True, timeout=120)
        logs = _docker('logs', container)
        after_config = json.loads(_docker('inspect', container).stdout)[0]
        _validate_config(after_config, spec)
        a.write_json(output / 'after-inspect.json', after_config)
        a.require(after_config['State']['Status'] == 'exited' and not after_config['State']['Running']
                  and not after_config['State']['OOMKilled'] and not after_config['State']['Error'], 'LA_LIFECYCLE')
        a.require(run.returncode == after_config['State']['ExitCode'], 'LA_START_EXIT_MISMATCH')
        a.write_json(output / 'start-control.json', {'argv': ['docker', 'start', '--attach', container], 'exit': run.returncode,
                                                    'stdout_sha256': a.digest(run.stdout), 'stderr_sha256': a.digest(run.stderr)})
        after = a.file_inventory(spec.subject.root)
        a.require(after == before, 'LA_SOURCE_AFTER_DRIFT')
        (output / 'stdout').write_bytes(logs.stdout)
        (output / 'stderr').write_bytes(logs.stderr)
        subject = json.loads(spec.subject.data)
        receipt = json.loads(spec.subject.receipt)
        evidence = {'schema_version': 1, 'verification_nonce': uuid.uuid4().hex,
            'launch_authority_revision': spec.authority_revision, 'launch_spec_sha256': _spec_sha256(spec),
            'subject_sha256': a.digest(spec.subject.data), 'runtime': spec.runtime, 'role': spec.role, 'variant': spec.variant,
            'source_revision': SOURCE_REVISION, 'source_manifest_sha256': subject['source_manifest_sha256'],
            'process_composition_sha256': receipt['process_composition_sha256'][spec.role],
            'classmap_sha256': subject['classmap_sha256'], 'packages_sha256': subject['packages_sha256'],
            'autoload_sha256': subject['autoload_sha256'], 'cache_sha256': a.digest(a.canonical(launch['cache'])),
            'primary': launch['primary'], 'container_id': container, 'image_digest': startup['image_digest'],
            'executable': startup['executable'], 'executable_sha256': startup['executable_sha256'], 'sapi': startup['sapi'],
            'argv': launch['argv'], 'cwd': launch['cwd'], 'environment_sha256': a.digest(a.canonical(launch['environment'])),
            'ini_files_sha256': a.digest(a.canonical(startup['ini_files'])), 'startup_profile_sha256': a.digest(spec.startup),
            'startup_audit_sha256': a.digest(spec.audit), 'resolved_config_sha256': a.digest(a.canonical(config)),
            'source_before_sha256': a.digest(a.canonical(before)), 'source_after_sha256': a.digest(a.canonical(after)),
            'exit': after_config['State']['ExitCode'], 'stdout_sha256': a.digest(logs.stdout), 'stderr_sha256': a.digest(logs.stderr)}
        a.write_json(output / 'actual-launch.json', evidence)
        value = _ActualLaunch(spec, a.canonical(evidence), _SEAL, _EPOCH)
        _ACTUALS[id(value)] = value
        return value
    finally:
        cleanup = subprocess.run(['docker', 'rm', container], capture_output=True, timeout=120)
        a.write_json(output / 'cleanup.json', {'argv': ['docker', 'rm', container], 'exit': cleanup.returncode,
                                             'stdout': cleanup.stdout.decode(), 'stderr': cleanup.stderr.decode()})
        a.require(cleanup.returncode == 0, 'LA_OWNED_CLEANUP_FAILED')

def validate_current_launch(actual, subject, runtime, role, variant):
    _current(actual, _ACTUALS, _ActualLaunch)
    _current(subject, _SUBJECTS, _Subject)
    a.require(actual.spec.subject is subject and (runtime, role, variant) ==
              (actual.spec.runtime, actual.spec.role, actual.spec.variant), 'LA_CONTEXT_REUSE')
    a.require(not actual.spec.review_pending, 'LA_1_LA_2_INDEPENDENT_REVIEW_PENDING')
    a.require(actual.spec.controller_sha256 == a.digest(Path(__file__).read_bytes()), 'LA_CONTROLLER_DRIFT')
    current = _derive_launch(subject, runtime, role, variant)
    a.require(current.launch == actual.spec.launch and current.startup == actual.spec.startup
              and current.audit == actual.spec.audit, 'LA_STALE_LAUNCH')
    a.require(a.canonical(a.file_inventory(subject.root)) == subject.inventory, 'LA_CURRENT_SOURCE_DRIFT')
    # Held common verified_build_subject must re-derive subject before enabling this.
    raise ValueError('LA_COMMON_BUILD_SUBJECT_HOOK_PENDING')

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('command', choices=['candidate', 'status'])
    parser.add_argument('--artifact')
    parser.add_argument('--output')
    parser.add_argument('--runtime', default='learning')
    parser.add_argument('--role', default='console')
    parser.add_argument('--variant', default='cold')
    args = parser.parse_args()
    if args.command == 'status':
        print(a.canonical({'LA_1': 'independent_review_pending', 'LA_2': 'independent_review_pending',
                           'common_build_subject_hook': 'root_lease_and_review_pending', 'source_acceptance': False}).decode())
        return
    a.require(args.artifact and args.output, 'Candidate artifact/output required')
    spec = _derive_candidate_launch(args.artifact, args.runtime, args.role, args.variant)
    actual = execute_primary(spec, args.output)
    print(actual.evidence.decode())

if __name__ == '__main__':
    try:
        main()
    except (ValueError, KeyError, OSError, subprocess.SubprocessError) as error:
        print(str(error), file=__import__('sys').stderr)
        raise SystemExit(1)

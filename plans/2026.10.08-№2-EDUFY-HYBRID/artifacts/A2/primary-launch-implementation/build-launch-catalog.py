#!/usr/bin/env python3
import hashlib, json, sys
from pathlib import Path
ROOT = Path('/home/vostrikov/projects/edufy')
sys.path.insert(0, str(ROOT / 'scripts/hybrid'))
import artifacts as a
SOURCE = '8f5a6e22fe289976da6ed5d589db5a8cce4fa0f8'
PINS = 'b8ad741f41cf9b648ca96dab173e642fa45d553b'
BASE = ROOT / 'storage/hybrid/primary-launch-implementation'
NATIVE = BASE / 'native-audit'
TREE = BASE / 'learning-cold'
receipt = a.read_json(TREE / 'artifact.json')
inspection = a.invoke_projection('inspect', TREE / 'artifact.json', TREE, None, 'target')
a.write_json(BASE / 'composer-inspection.json', inspection)
native = a.read_json(NATIVE / 'native-bytes.json')
state = a.read_json(NATIVE / 'state.stdout')
canonical_state = {k: v for k, v in state.items() if k != 'included_files'}
for key in ('wrappers', 'extensions'): canonical_state[key] = sorted(canonical_state[key])
info = (NATIVE / 'info.stdout').read_text()
ini_lines = (NATIVE / 'ini.stdout').read_text()
scanned = [p.strip().rstrip(',') for p in ini_lines.split('Additional .ini files parsed:')[1].strip().splitlines()]
selected_ini = {p: native['files'][p] for p in scanned}
ext = {}
for name in state['extensions']:
    path = next((p for p in native['files'] if p.endswith('/' + name + '.so')), None)
    ext[name] = {'binary_path': path, 'binary_sha256': native['files'].get(path)}
environment = dict(x.split('=', 1) for x in a.read_json(NATIVE / 'state-inspect.json')['Config']['Env'])
source_free = a.read_json(NATIVE / 'source-free-check.json')
assert not source_free['module_paths']
assert all(p['type'] == '5' for p in source_free['application_paths'])
source = a.document(PINS, 'artifacts')['profiles']['learning']
for record in source['source_files']:
    assert a.digest(a.committed(SOURCE, record['path'])) == record['sha256']
    assert a.digest(a.committed(PINS, record['path'])) == record['sha256']
audit = {'schema_version': 1, 'status': 'independent_review_pending',
    'image_digest': native['image_digest'], 'executable': '/usr/local/bin/php',
    'executable_sha256': native['files']['/usr/local/bin/php'],
    'php_version': state['php_version'], 'sapi': state['sapi'],
    'launch_contract': 'direct native console PHP; inherited shell entrypoint is not executed',
    'environment': environment, 'ini_files': selected_ini, 'extensions': ext,
    'native_bytes': native['files'], 'source_free': source_free,
    'image_native_hash_inspection': a.read_json(BASE / 'native-hash-inspection/control.json'),
    'image_native_hash_evidence': {p.name: a.digest(p.read_bytes()) for p in (BASE / 'native-hash-inspection').iterdir() if p.is_file()},
    'initial_state': canonical_state, 'initial_state_sha256': a.digest(a.canonical(canonical_state)),
    'collector_path': 'scripts/hybrid/source-load-state.php',
    'collector_sha256': a.digest((ROOT / 'scripts/hybrid/source-load-state.php').read_bytes()),
    'collector_stdout_sha256': a.digest((NATIVE / 'state.stdout').read_bytes()),
    'collector_included_files': state['included_files'],
    'evidence': {p.name: a.digest(p.read_bytes()) for p in NATIVE.iterdir() if p.is_file()},
    'constraints': ['read-only rootfs and source', 'network none', 'no published ports', 'healthcheck disabled',
                    'no shell entrypoint', 'no -n/-d/prepend/reset', 'no credentials', 'cold cache'],
    'unresolved': ['Native built-in and shared module source/build provenance has not been independently bound to these exact bytes.',
                   'Redis native MINIT/RINIT and reachable hooks require versioned source/build binding; module name and clean snapshot alone do not prove prior execution absence.',
                   'External immutable launch authority revision and common startup allowlist require independent review and root integration.',
                   'verified_build_subject common hook is held pending separate reviewed provenance factoring.'],
    'sources': ['https://github.com/php/php-src/blob/php-8.5.8/sapi/cli/php_cli.c',
                'https://github.com/php/php-src/blob/php-8.5.8/main/main.c',
                'https://www.php.net/manual/en/function.get-loaded-extensions.php',
                'https://docs.docker.com/reference/cli/docker/container/create/']}
a.write_json(ROOT / 'architecture/authority/php-cli-startup-v1.json', audit)
startup = {'image_digest': native['image_digest'], 'php_version': state['php_version'], 'sapi': 'cli',
    'executable': '/usr/local/bin/php', 'executable_sha256': native['files']['/usr/local/bin/php'],
    'ini_selection': {'compiled_path': '/usr/local/etc/php', 'compiled_scan_dirs': '/usr/local/etc/php/conf.d',
                      'loaded_file': None, 'scanned_files': scanned},
    'ini_files': selected_ini, 'extensions': ext, 'wrappers': sorted(state['wrappers']),
    'initial_state_sha256': audit['initial_state_sha256'],
    'audit': {'path': 'architecture/authority/php-cli-startup-v1.json',
              'sha256': a.digest((ROOT / 'architecture/authority/php-cli-startup-v1.json').read_bytes())}}
identity = {'runtime': 'learning', 'process': 'console', 'revision': PINS,
            'composition_sha256': receipt['process_composition_sha256']['console'], 'packages_sha256': receipt['packages_sha256']}
launch = {'startup_profile': 'php-cli-startup-v1', 'primary': {'path': 'artisan', 'sha256': receipt['files']['artisan']},
    'argv': ['/app/artisan', 'list', '--raw'], 'cwd': '/app', 'environment': environment,
    'filesystem': {'owner_tree_sha256': a.tree_sha256(TREE), 'read_only': True, 'source_free_base_digest': native['image_digest']},
    'cache': {'mode': 'cold', 'identity': identity, 'files': {}}}
subject = {'source_manifest_sha256': receipt['source_sha256'], 'root_lock_sha256': receipt['root_lock_sha256'],
    'projected_lock_sha256': receipt['projected_lock_sha256'], 'packages_sha256': receipt['packages_sha256'],
    'classmap_sha256': a.digest(a.canonical(inspection['classmap'])), 'autoload_sha256': receipt['autoload_sha256'],
    'profiles': {'console': {'cold': launch}}}
catalog = {'schema_version': 1, 'startup_profiles': {'php-cli-startup-v1': startup}, 'subjects': {SOURCE: {'learning': subject}}}
a.write_json(ROOT / 'architecture/manifests/launches.json', catalog)
print(a.canonical({'catalog_sha256': a.digest((ROOT / 'architecture/manifests/launches.json').read_bytes()),
    'audit_sha256': startup['audit']['sha256'], 'startup_profile_sha256': a.digest(a.canonical(startup)),
    'subject_sha256': a.digest(a.canonical(subject)), 'classmap_sha256': subject['classmap_sha256']}).decode())

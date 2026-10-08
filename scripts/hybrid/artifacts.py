#!/usr/bin/env python3
"""Closed owner artifacts from Git objects and audited, in-project package snapshots."""
import argparse
import hashlib
import io
import importlib.util
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tarfile
import uuid

ROOT = Path(__file__).resolve().parents[2]
MANIFEST = 'architecture/manifests/artifacts.json'
INPUT_MANIFESTS = ['profiles', 'composition', 'kernel', 'contracts', 'packages', 'artifacts']
EXCLUDED_PARTS = {'tests', '.git', 'node_modules', '__pycache__'}
_COVERAGE_MODULE = None


def source_coverage_api():
    global _COVERAGE_MODULE
    if _COVERAGE_MODULE is None:
        spec = importlib.util.spec_from_file_location('edufy_source_coverage', ROOT / 'scripts/hybrid/source-coverage.py')
        _COVERAGE_MODULE = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(_COVERAGE_MODULE)
    return _COVERAGE_MODULE


def build_projection(name, value):
    """Context-specific omission whitelist; never strip arbitrary record/capability keys."""
    import copy
    projected = copy.deepcopy(value)
    def source_spec(spec):
        for key in ('source_edges_status', 'source_edges_coverage'):
            spec.pop(key, None)
        edges = spec.get('source_edges', {})
        for edge in edges.values() if isinstance(edges, dict) else edges:
            edge.pop('proof', None)
    if name == 'composition':
        source_spec(projected)
    elif name == 'artifacts':
        for spec in projected.get('profiles', {}).values():
            source_spec(spec)
    elif name == 'source':
        source_spec(projected)
    return projected


def require(condition, message):
    if not condition:
        raise ValueError(message)


def canonical(value):
    def check(item):
        require(not isinstance(item, float), 'Floating point values are forbidden in canonical artifact data')
        if isinstance(item, dict):
            require(all(isinstance(key, str) for key in item), 'Canonical object keys must be strings')
            for child in item.values():
                check(child)
        elif isinstance(item, list):
            for child in item:
                check(child)
    check(value)
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(',', ':'), allow_nan=False).encode()


def digest(data):
    return hashlib.sha256(data).hexdigest()


def read_json(path):
    return json.loads(Path(path).read_bytes())


def write_json(path, value):
    Path(path).parent.mkdir(parents=True, exist_ok=True)
    Path(path).write_bytes(canonical(value) + b'\n')


def safe_relative(value):
    require(isinstance(value, str) and value and '\\' not in value, 'Invalid relative path')
    path = Path(value)
    require(not path.is_absolute() and all(p not in ('..', '.') for p in path.parts), 'Path escapes input root: ' + value)
    require(not any(p.lower() == 'insiders' for p in path.parts), 'Excluded project path')
    return path


def local(value, *, exists=True):
    path = Path(value)
    if not path.is_absolute():
        path = ROOT / safe_relative(str(path))
    require(path.is_relative_to(ROOT), 'Only in-project inputs/outputs are permitted: ' + str(path))
    walk = ROOT
    for part in path.relative_to(ROOT).parts:
        require(part not in ('..', '.'), 'Invalid path component')
        walk /= part
        require(not walk.is_symlink(), 'Symlink forbidden: ' + str(walk))
    require(path.resolve().is_relative_to(ROOT), 'Resolved path escapes project')
    if exists:
        require(path.exists(), 'Missing input: ' + str(path))
    return path


def file_inventory(root, *, ignored=()):
    result = {}
    for base, directories, files in os.walk(root, followlinks=False):
        for name in directories + files:
            path = Path(base) / name
            require(not path.is_symlink(), 'Symlink forbidden: ' + str(path))
        directories[:] = sorted(d for d in directories if d not in ignored)
        for name in sorted(files):
            path = Path(base) / name
            require(path.is_file(), 'Non-regular input: ' + str(path))
            result[path.relative_to(root).as_posix()] = digest(path.read_bytes())
    return dict(sorted(result.items()))


def tree_sha256(root):
    # Compatible with the immutable A1 path-package digest.
    state = hashlib.sha256()
    for relative in file_inventory(root, ignored={'.git'}):
        state.update(relative.encode() + b'\0')
        state.update((root / relative).read_bytes() + b'\0')
    return state.hexdigest()


def git(*args, env=None):
    return subprocess.check_output(['git', '-C', str(ROOT), *args], env=env)


def revision(value):
    require(re.fullmatch('[0-9a-f]{40}', value or ''), 'Full immutable Git revision required')
    git('cat-file', '-e', value + '^{commit}')
    return value


def committed(rev, path):
    safe_relative(path)
    mode = git('ls-tree', rev, '--', path).decode().split(' ', 1)[0]
    require(mode in {'100644', '100755'}, 'Missing/non-regular committed file: ' + path)
    return git('show', rev + ':' + path)


def document(rev, name):
    return json.loads(committed(rev, 'architecture/manifests/' + name + '.json'))


def snapshot_packages(rev, output):
    lock = json.loads(committed(rev, 'composer.lock'))
    catalog = {p['composer_name']: p for p in document(rev, 'packages')['packages'] if p['availability'] == 'installed'}
    installed = {p['name']: p for p in read_json(local('vendor/composer/installed.json'))['packages']}
    output.mkdir(parents=True, exist_ok=True)
    receipt = {'schema_version': 1, 'root_lock_sha256': digest(committed(rev, 'composer.lock')), 'packages': {}}
    for record in lock['packages']:
        name = record['name']
        current = installed.get(name)
        require(current is not None, 'Locked package not installed: ' + name)
        for key in ['name', 'version', 'require', 'provide', 'replace', 'conflict', 'autoload', 'extra', 'dist', 'source']:
            require(current.get(key) == record.get(key), f'Installed/lock metadata mismatch: {name}:{key}')
        package = local('vendor/' + name)
        require(digest((package / 'composer.json').read_bytes()) == catalog[name]['provenance']['installed_composer_sha256'], 'Package composer source drift: ' + name)
        tree_hash = tree_sha256(package)
        if record.get('dist', {}).get('type') == 'path':
            require(tree_hash == catalog[name]['provenance']['installed_tree_sha256'], 'A1 private package tree drift: ' + name)
        inventory = file_inventory(package, ignored={'.git'})
        blob = output / (tree_hash + '.tar')
        buffer = io.BytesIO()
        with tarfile.open(fileobj=buffer, mode='w', format=tarfile.PAX_FORMAT) as archive:
            for relative in inventory:
                data = (package / relative).read_bytes()
                info = tarfile.TarInfo(relative)
                info.size = len(data)
                info.mode = 0o644
                archive.addfile(info, io.BytesIO(data))
        archive_bytes = buffer.getvalue()
        if blob.exists():
            require(blob.read_bytes() == archive_bytes, 'Existing package blob differs')
        else:
            blob.write_bytes(archive_bytes)
        receipt['packages'][name] = {'version': record['version'], 'record_sha256': digest(canonical(record)),
            'tree_sha256': tree_hash, 'archive': blob.name, 'archive_sha256': digest(archive_bytes), 'files': inventory,
            'source': record.get('source'), 'dist': record.get('dist'), 'external_path_read': False}
    target = output / ('inputs-' + receipt['root_lock_sha256'] + '.json')
    write_json(target, receipt)
    print(canonical({'receipt': str(target.relative_to(ROOT)), 'sha256': digest(target.read_bytes()), 'packages': len(receipt['packages'])}).decode())


def contracts_entries(value):
    entries = value.get('contracts', value.get('exports', value.get('files', [])))
    return list(entries.values()) if isinstance(entries, dict) else entries


def refresh_manifest():
    """Expand reviewed ownership rules into a reviewable positive per-file manifest."""
    profiles = read_json(local('architecture/manifests/profiles.json'))['profiles']
    composition = read_json(local('architecture/manifests/composition.json'))
    kernel = read_json(local('architecture/manifests/kernel.json'))
    contracts = read_json(local('architecture/manifests/contracts.json'))
    old = read_json(local(MANIFEST)) if local(MANIFEST, exists=False).exists() else {'profiles': {}}
    lock_bytes = local('composer.lock').read_bytes()
    locked_packages = json.loads(lock_bytes)['packages']
    result = {'schema_version': 1, 'authority': 'positive_runtime_source_inventory',
        'package_inputs': {'root_lock_sha256': digest(lock_bytes), 'packages': {
            package['name']: {'record_sha256': digest(canonical(package)),
                'tree_sha256': tree_sha256(local('vendor/' + package['name']))}
            for package in locked_packages}}, 'profiles': {}}
    for profile in profiles:
        runtime = profile['id']
        previous = old.get('profiles', {}).get(runtime, {})
        sources = {}

        def add(relative, kind, owner, reason):
            path = local(relative)
            require(path.is_file(), 'Source must be a regular file: ' + relative)
            sources[relative] = {'path': relative, 'sha256': digest(path.read_bytes()), 'kind': kind, 'owner': owner, 'reason': reason}

        for relative in ['artisan', 'public/index.php']:
            add(relative, 'bootstrap', 'kernel', 'guarded runtime entrypoint')
        for folder in ['bootstrap', 'app']:
            for path in sorted((ROOT / folder).rglob('*.php')):
                relative = path.relative_to(ROOT).as_posix()
                if relative.startswith('bootstrap/cache/') or relative == 'app/Console/Commands/BootstrapCommand.php':
                    continue
                add(relative, 'technical', 'kernel', 'reviewed composition bootstrap')
        for module in profile['modules']:
            for directory in ['src', 'routes', 'config', 'database/migrations', 'resources']:
                location = ROOT / 'Modules' / module / directory
                if location.exists():
                    for relative in file_inventory(location, ignored=EXCLUDED_PARTS):
                        add((location / relative).relative_to(ROOT).as_posix(), 'owner', runtime, 'owning module ' + module)
        for entry in kernel['files']:
            add(entry.get('destination') or entry['source']['path'], 'technical', 'kernel', 'accepted exact kernel entry')
        for entry in contracts_entries(contracts):
            if runtime in entry['consumers']:
                add(entry['source']['path'], 'contract', entry['owner'], 'exact contract export ' + entry['class'])
        for role in composition['profiles'][runtime]['processes'].values():
            for path in role['config']:
                add(path, 'config', runtime, 'explicit process config')
            for record_id in role['records']:
                record = composition['records'][record_id]
                if record['kind'] == 'route' and record.get('path') and not record['path'].startswith('vendor/'):
                    add(record['path'], 'route', runtime, 'explicit process route ' + record_id)
        exclusions = previous.get('excluded_surfaces', [])
        for exclusion in exclusions:
            require(all(exclusion.get(k) for k in ['path', 'seam_id', 'capability', 'admission_record_ids']), 'Incomplete excluded surface')
            sources.pop(exclusion['path'], None)
        roots = ['laravel/framework']
        if runtime in {'platform', 'government'}:
            roots.append('opis/json-schema')
        if runtime in {'identity', 'school', 'government'}:
            roots += ['axioma-studio/azguard-core', 'axioma-studio/azguard-context']
        if runtime == 'community':
            roots.append('axioma-studio/chatom')
        result['profiles'][runtime] = {'modules': profile['modules'], 'package_roots': sorted(roots),
            'satisfiers': previous.get('satisfiers', {}), 'source_files': [sources[p] for p in sorted(sources)],
            'source_edges': [edge for edge in composition.get('source_edges', {}).values() if edge.get('runtime') == runtime],
            'source_edges_status': composition.get('source_edges_status', {}).get(runtime, 'pending'), 'excluded_surfaces': exclusions}
        pointer = composition.get('source_edges_coverage')
        if pointer is not None:
            bundle = read_json(local(pointer['path']))
            if runtime in bundle.get('profiles', {}):
                result['profiles'][runtime]['source_edges_coverage'] = bundle['profiles'][runtime]['coverage']
    (ROOT / MANIFEST).write_text(json.dumps(result, ensure_ascii=False, indent=2) + '\n')
    print(canonical({'manifest': MANIFEST, 'profiles': len(result['profiles']), 'review_required': True}).decode())


def selected_composition(composition, runtime):
    require(runtime in composition['profiles'], 'Unknown runtime')
    profile = composition['profiles'][runtime]
    ids = set()
    for process in profile['processes'].values():
        ids.update(process['records'])
    records = {key: composition['records'][key] for key in sorted(ids)}
    capabilities = {record['capability'] for record in records.values() if record.get('capability')}
    return {'schema_version': composition['schema_version'], 'catalog_version': composition.get('catalog_version', 1),
            'profiles': {runtime: profile}, 'records': records,
            'capabilities': {key: value for key, value in composition.get('capabilities', {}).items()
                if key in capabilities or value.get('owner') == runtime}}


def invoke_projection(mode, input_path, output, composer, php):
    if php == 'target':
        return target_projection(mode, input_path, output)
    proc = subprocess.run([php, str(ROOT / 'scripts/hybrid/composer-projection.php'), '--mode', mode,
        '--project', str(ROOT), '--input', str(input_path), '--output', str(output), '--composer', composer],
        text=True, capture_output=True, cwd=ROOT)
    require(proc.returncode == 0, 'Composer projection failed: ' + proc.stderr.strip())
    return json.loads(proc.stdout)


def target_projection(mode, input_path, output):
    result = target_php([str(ROOT / 'scripts/hybrid/composer-projection.php'), '--mode', mode, '--project', str(ROOT),
        '--input', str(input_path), '--output', str(output), '--composer', '/usr/bin/composer'], output, {})
    require(result.returncode == 0, 'Target Composer projection failed: ' + result.stdout[-2500:] + result.stderr[-500:])
    payload = json.loads(next(line for line in reversed(result.stdout.splitlines()) if line.startswith('{')))
    payload['target_image'] = 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
    return payload


def target_php(command, writable_root, extra_env=None):
    """Run pinned target tooling with an RO checkout and only task output writable."""
    require(isinstance(command, list) and command and all(isinstance(arg, str) for arg in command), 'PHP argv list required')
    extra_env = extra_env or {}
    require(all(isinstance(k, str) and isinstance(v, str) for k, v in extra_env.items()), 'String environment required')
    output = local(writable_root)
    require(output != ROOT and len(output.relative_to(ROOT).parts) >= 3, 'Target tooling needs a bounded task output')
    control = local('storage/hybrid/a2-tooling', exists=False)
    control.mkdir(parents=True, exist_ok=True)
    invocation = control / ('invocation-' + uuid.uuid4().hex[:12])
    invocation.mkdir()
    target_path = lambda p: '/app/' + local(p).relative_to(ROOT).as_posix()
    translate = lambda arg: '/app' if arg == str(ROOT) else arg.replace(str(ROOT) + '/', '/app/')
    # Compose interpolates JSON string values too; preserve literal PHP/env dollars.
    compose_literal = lambda arg: translate(arg).replace('$', '$$')
    override = {'services': {'tooling': {
        'command': [compose_literal(arg) for arg in command],
        'environment': {key: compose_literal(value) for key, value in extra_env.items()},
        'volumes': [{'type': 'bind', 'source': str(output), 'target': target_path(output)}]}}}
    write_json(invocation / 'compose.json', override)
    env = {key: value for key, value in os.environ.items() if key in {'PATH', 'HOME', 'DOCKER_HOST', 'DOCKER_CONTEXT', 'DOCKER_CONFIG', 'XDG_RUNTIME_DIR'}}
    env.update(EDUFY_A2_UID=str(os.getuid()), EDUFY_A2_GID=str(os.getgid()), EDUFY_A2_OUTPUT=str(invocation))
    project = 'edufy_hybrid_a2_' + invocation.name.replace('-', '_')
    command = ['docker', 'compose', '-p', project, '-f', str(ROOT / 'docker/compose.hybrid-tooling.yaml'), '-f', str(invocation / 'compose.json')]
    config = subprocess.run(command + ['config', '--format', 'json'], env=env, text=True, capture_output=True, check=True)
    service = json.loads(config.stdout)['services']['tooling']
    require(service['network_mode'] == 'none' and service.get('read_only') is True and not service.get('ports'), 'Unsafe target tooling config')
    for mount in service['volumes']:
        require(mount['type'] == 'bind', 'Unexpected tooling volume')
        local(mount['source'])
        require(mount.get('read_only') or mount['source'] in {str(output), str(invocation)}, 'Unbounded writable tooling mount')
    try:
        result = subprocess.run(command + ['up', '--abort-on-container-exit', '--exit-code-from', 'tooling'], env=env, text=True, capture_output=True)
        container = subprocess.run(command + ['ps', '-a', '-q', 'tooling'], env=env, text=True, capture_output=True, check=True).stdout.strip()
        require(re.fullmatch('[0-9a-f]{12,64}', container), 'Expected exactly one owned tooling container')
        # Direct Docker logs preserve a final unterminated stdout chunk; Compose
        # line formatting can drop that chunk even after a successful exit.
        logs = subprocess.run(['docker', 'logs', container], env=env, text=True, capture_output=True, check=True)
        (invocation / 'output.log').write_text(logs.stdout + logs.stderr)
        return subprocess.CompletedProcess(command, result.returncode, logs.stdout, logs.stderr)
    finally:
        cleanup = subprocess.run(command + ['down'], env=env, text=True, capture_output=True)
        (invocation / 'cleanup.log').write_text(cleanup.stdout + cleanup.stderr)
        require(cleanup.returncode == 0, 'Target tooling cleanup failed; inspect ' + str(invocation))


def unpack_package(inputs, record, destination):
    archive = local(inputs / safe_relative(record['archive']))
    data = archive.read_bytes()
    require(digest(data) == record['archive_sha256'], 'Package archive digest mismatch')
    destination.mkdir(parents=True, exist_ok=False)
    with tarfile.open(fileobj=io.BytesIO(data)) as tar:
        members = tar.getmembers()
        require(len(members) == len(record['files']), 'Archive inventory count mismatch')
        seen = set()
        for member in members:
            relative = str(safe_relative(member.name))
            require(member.isfile() and relative not in seen and relative in record['files'], 'Unsafe/extra archive member')
            seen.add(relative)
            content = tar.extractfile(member).read()
            require(digest(content) == record['files'][relative], 'Package member digest mismatch')
            target = destination / relative
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(content)
    require(tree_sha256(destination) == record['tree_sha256'], 'Materialized package tree differs')


def prepare(rev, runtime, inputs_path, output, composer, php, *, candidate=False):
    require(not output.exists() or not any(output.iterdir()), 'Output must be new/empty: ' + str(output))
    output.mkdir(parents=True, exist_ok=True)
    manifests = {name: document(rev, name) for name in INPUT_MANIFESTS}
    require(runtime in manifests['artifacts']['profiles'], 'Unknown artifact runtime')
    spec = manifests['artifacts']['profiles'][runtime]
    require(candidate or spec.get('source_edges_status') == 'accepted', 'Source closure/admission attribution is pending: ' + runtime)
    profile = next((p for p in manifests['profiles']['profiles'] if p['id'] == runtime), None)
    require(profile and spec['modules'] == profile['modules'], 'Runtime module ownership mismatch')
    inputs = read_json(inputs_path)
    require(inputs['root_lock_sha256'] == digest(committed(rev, 'composer.lock')), 'Package receipt belongs to another lock')
    pinned_inputs = manifests['artifacts']['package_inputs']
    require(pinned_inputs['root_lock_sha256'] == inputs['root_lock_sha256'], 'Committed package inputs belong to another lock')
    composition = selected_composition(manifests['composition'], runtime)
    require(set(composition['profiles'][runtime]['processes']) == set(profile['process_roles']), 'Process pair drift')
    seen = set()
    for source in spec['source_files']:
        path = source['path']
        safe_relative(path)
        require(path not in seen, 'Duplicate source path')
        seen.add(path)
        if path.startswith('Modules/'):
            module = path.split('/')[1]
            require(module in spec['modules'] or source['kind'] == 'contract', 'Foreign business file in manifest: ' + path)
        data = committed(rev, path)
        require(digest(data) == source['sha256'], 'Committed source digest mismatch: ' + path)
        target = output / path
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_bytes(data)
    for source in spec['source_files']:
        if source['kind'] == 'contract':
            require(any(entry['source']['path'] == source['path'] and entry['source']['sha256'] == source['sha256']
                and runtime in entry['consumers'] for entry in contracts_entries(manifests['contracts'])), 'Unapproved contract file')
    write_json(output / 'runtime/composition.json', composition)
    for edge in ([] if candidate else spec['source_edges']):
        if edge.get('load_stage') == 'inert_body':
            proof = edge.get('proof', {})
            require(proof.get('path') and proof.get('sha256'), 'Missing immutable admission proof')
            proof_bytes = committed(rev, proof['path'])
            require(digest(proof_bytes) == proof['sha256'], 'Committed admission proof differs')
            proof_path = 'runtime/admission-proofs/' + proof['sha256'] + '.json'
            target = output / proof_path
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(proof_bytes)
            edge['proof'] = dict(proof, path=proof_path)
    if not candidate:
        pointer = spec.get('source_edges_coverage')
        require(pointer is not None, 'Accepted artifact requires exact reviewed coverage input')
        coverage_bytes = committed(rev, pointer['path'])
        require(digest(coverage_bytes) == pointer['sha256'], 'Committed source coverage differs')
        coverage_path = 'runtime/source-coverage.json'
        (output / coverage_path).write_bytes(coverage_bytes)
        spec['source_edges_coverage'] = {'path': coverage_path, 'sha256': pointer['sha256']}
    work = output / '.build-inputs'
    work.mkdir()
    for filename in ['composer.json', 'composer.lock']:
        (work / filename).write_bytes(committed(rev, filename))
    # Exact file classmap also supports relocated legacy FQNs without broad foreign prefixes.
    classmap = [s['path'] for s in spec['source_files'] if s['path'].endswith('.php')
                and s['kind'] in {'owner', 'technical', 'contract'} and not s['path'].startswith(('bootstrap/', 'config/'))]
    project_input = {'runtime': runtime, 'revision': rev, 'lock': (work / 'composer.lock').relative_to(ROOT).as_posix(), 'composer_json': (work / 'composer.json').relative_to(ROOT).as_posix(),
        'roots': spec['package_roots'], 'satisfiers': spec['satisfiers'], 'autoload': {'classmap': classmap},
        'suffix': digest(canonical({'runtime': runtime, 'revision': rev, 'spec': build_projection('source', spec)}))[:32]}
    write_json(work / 'input.json', project_input)
    plan = invoke_projection('plan', work / 'input.json', work, composer, php)
    package_catalog = {p['composer_name']: p for p in manifests['packages']['packages'] if p['availability'] == 'installed'}
    for package in plan['packages']:
        name = package['name']
        require(runtime in package_catalog[name]['consumer_profiles'], 'Package not admitted for runtime: ' + name)
        require(name in inputs['packages'], 'Missing locked package snapshot: ' + name)
        package_input = inputs['packages'][name]
        require(package_input['record_sha256'] == digest(canonical(package)), 'Package snapshot/lock record mismatch')
        require(pinned_inputs['packages'].get(name) == {key: package_input[key] for key in ['record_sha256', 'tree_sha256']},
                'Package snapshot differs from committed byte provenance: ' + name)
        unpack_package(inputs_path.parent, package_input, output / 'vendor' / name)
    for filename in ['composer.json', 'composer.lock']:
        shutil.copyfile(work / filename, output / filename)
    tooling = invoke_projection('finalize', work / 'projection.json', output, composer, php)
    source_hash = digest(canonical(spec['source_files']))
    package_receipt = {p['name']: inputs['packages'][p['name']] for p in plan['packages']}
    write_json(output / 'runtime/packages.json', {'schema_version': 1, 'packages': package_receipt, 'edges': plan['edges']})
    write_json(output / 'runtime/source.json', spec)
    write_json(output / 'runtime/contracts.json', {'schema_version': 1, 'contracts': [c for c in contracts_entries(manifests['contracts']) if runtime in c['consumers']]})
    shutil.rmtree(work)
    shutil.rmtree(output / '.composer-tooling')
    inventory = file_inventory(output)
    autoload = {p: h for p, h in inventory.items() if p == 'vendor/autoload.php' or p.startswith('vendor/composer/')}
    process_hashes = {role: digest(canonical({'process': process,
        'records': {key: composition['records'][key] for key in process['records']}}))
        for role, process in composition['profiles'][runtime]['processes'].items()}
    receipt = {'schema_version': 0, 'source_gate_state': 'quarantined',
        'input_manifest_hashing': 'build_projection_v1', 'runtime': runtime, 'allowed_processes': profile['process_roles'], 'revision': rev,
        'composition_path': 'runtime/composition.json', 'composition_sha256': inventory['runtime/composition.json'],
        'process_composition_sha256': process_hashes, 'source_sha256': source_hash,
        'packages_sha256': inventory['runtime/packages.json'], 'autoload_sha256': digest(canonical(autoload)),
        'config_sha256': digest(canonical({p: h for p, h in inventory.items() if p.startswith('config/')})),
        'contracts_sha256': inventory['runtime/contracts.json'], 'root_lock_sha256': inputs['root_lock_sha256'],
        'projected_lock_sha256': inventory['composer.lock'], 'toolchain': tooling, 'files': inventory,
        'input_manifest_sha256': {name: digest(canonical(build_projection(name, manifests[name]))) for name in INPUT_MANIFESTS}}
    write_json(output / 'artifact.json', receipt)
    if candidate:
        return verify(output, composer, php, _candidate=True)
    # Even accepted inputs never expose a production receipt before actual closure.
    result = verify(output, composer, php, _candidate=True, _closure=True)
    receipt['schema_version'] = 1
    receipt['source_gate_state'] = 'accepted'
    temporary = output / '.promotion-receipt'
    write_json(temporary, receipt)
    os.replace(temporary, output / 'artifact.json')
    return dict(result, status='materialized_source_verified', artifact_sha256=digest((output / 'artifact.json').read_bytes()))


def verify(output, composer=None, php=None, *, _candidate=False, _closure=False):
    receipt = read_json(output / 'artifact.json')
    require(receipt['schema_version'] == (0 if _candidate else 1), 'Quarantined candidate is not an accepted artifact' if not _candidate else 'Candidate schema required')
    if _candidate:
        require(receipt.get('source_gate_state') == 'quarantined', 'Candidate quarantine state required')
    else:
        require(receipt.get('source_gate_state') == 'accepted', 'Accepted source gate receipt required')
    inventory = file_inventory(output)
    inventory.pop('artifact.json', None)
    # This verifies the immutable cold build input. Runtime cache generations are
    # separately validated by CacheIdentity and must not enter an image implicitly.
    require(inventory == receipt['files'], 'Artifact file inventory mismatch (extra, missing or changed file)')
    composition = read_json(output / receipt['composition_path'])
    require(set(composition['profiles']) == {receipt['runtime']}, 'Foreign runtime composition')
    for role, process in composition['profiles'][receipt['runtime']]['processes'].items():
        require(receipt['process_composition_sha256'][role] == digest(canonical({'process': process,
            'records': {key: composition['records'][key] for key in process['records']}})), 'Process composition digest mismatch')
    require(receipt['composition_sha256'] == inventory['runtime/composition.json'], 'Composition bytes mismatch')
    for record in composition['records'].values():
        source = record.get('source', {})
        if record.get('disposition') in {'active', 'pending_capability'} and source.get('path', '').endswith('.php'):
            require(inventory.get(source['path']) == source.get('sha256'), 'Active registration source bytes missing/different: ' + record['id'])
    require(receipt['packages_sha256'] == inventory['runtime/packages.json'], 'Package receipt bytes mismatch')
    require(receipt['contracts_sha256'] == inventory['runtime/contracts.json'], 'Contract receipt bytes mismatch')
    require(receipt['projected_lock_sha256'] == inventory['composer.lock'], 'Projected lock bytes mismatch')
    autoload = {p: h for p, h in inventory.items() if p == 'vendor/autoload.php' or p.startswith('vendor/composer/')}
    require(receipt['autoload_sha256'] == digest(canonical(autoload)), 'Autoload metadata digest mismatch')
    require(receipt['config_sha256'] == digest(canonical({p: h for p, h in inventory.items() if p.startswith('config/')})), 'Config files digest mismatch')
    spec = read_json(output / 'runtime/source.json')
    require(_candidate or spec.get('source_edges_status') == 'accepted', 'Source closure admission incomplete')
    require(spec['modules'] == composition['profiles'][receipt['runtime']]['modules'], 'Owner module sets differ')
    require(receipt['source_sha256'] == digest(canonical(spec['source_files'])), 'Source manifest digest mismatch')
    declared = {s['path']: s for s in spec['source_files']}
    require(len(declared) == len(spec['source_files']), 'Duplicate declared source')
    exports = contracts_entries(read_json(output / 'runtime/contracts.json'))
    for path, source in declared.items():
        require(inventory.get(path) == source['sha256'], 'Declared source bytes differ: ' + path)
        if source['kind'] == 'contract':
            require(any(c['source']['path'] == path and c['source']['sha256'] == source['sha256']
                and receipt['runtime'] in c['consumers'] for c in exports), 'Undeclared contract source')
    for path in inventory:
        if path.startswith('Modules/'):
            require(path in declared, 'Undeclared module source')
            require(path.split('/')[1] in spec['modules'] or declared[path]['kind'] == 'contract', 'Foreign executable source')
    packages = read_json(output / 'runtime/packages.json')['packages']
    generated_php = {'vendor/autoload.php', *('vendor/composer/' + name for name in [
        'ClassLoader.php', 'InstalledVersions.php', 'autoload_classmap.php', 'autoload_files.php',
        'autoload_namespaces.php', 'autoload_psr4.php', 'autoload_real.php', 'autoload_static.php',
        'installed.php', 'platform_check.php'])}
    for path in inventory:
        if path.endswith('.php'):
            require(path in declared or path in generated_php or any(path.startswith('vendor/' + name + '/') for name in packages),
                    'PHP source has no declared/package/generated provenance: ' + path)
    lock = read_json(output / 'composer.lock')
    installed = read_json(output / 'vendor/composer/installed.json')
    require(not lock['packages-dev'] and not installed['dev'] and not installed['dev-package-names'], 'Dev metadata in final artifact')
    require(set(packages) == {p['name'] for p in lock['packages']} == {p['name'] for p in installed['packages']}, 'Package projection sets differ')
    for package in lock['packages']:
        require(digest(canonical(package)) == packages[package['name']]['record_sha256'], 'Projected lock package changed')
        require(tree_sha256(output / 'vendor' / package['name']) == packages[package['name']]['tree_sha256'], 'Installed package bytes differ from accepted input')
        actual = next(p for p in installed['packages'] if p['name'] == package['name'])
        for key in ['name', 'version', 'require', 'provide', 'replace', 'conflict', 'autoload', 'extra', 'dist', 'source']:
            require(actual.get(key) == package.get(key), 'Installed projection metadata differs: ' + package['name'] + ':' + key)
    inspection = invoke_projection('inspect', output / 'artifact.json', output, composer or shutil.which('composer'), php or 'target')
    for name, path in inspection['classmap'].items():
        require(path in inventory, 'Classmap targets missing/foreign path: ' + name)
    for path in inspection['autoload_files']:
        require(path in inventory and path.startswith('vendor/'), 'Unapproved autoload.files path')
    expected_files = []
    for package in lock['packages']:
        expected_files += ['vendor/' + package['name'] + '/' + p for p in package.get('autoload', {}).get('files', [])]
    require(set(expected_files) == set(inspection['autoload_files']), 'autoload.files differs from locked package metadata')
    expected_versions = set(packages) | {'edufy/runtime-' + receipt['runtime']}
    for package in lock['packages']:
        expected_versions.update(package.get('provide', {}))
        expected_versions.update(package.get('replace', {}))
    expected_versions.difference_update(inspection['platform_virtuals'])
    require(set(inspection['installed_versions']) == expected_versions, 'InstalledVersions package/virtual set differs')
    if not _candidate or _closure:
        pointer = spec.get('source_edges_coverage')
        require(isinstance(pointer, dict) and set(pointer) == {'path', 'sha256'}, 'Accepted artifact requires exact source coverage pointer')
        coverage_path = output / safe_relative(pointer['path'])
        require(pointer['path'] in inventory and digest(coverage_path.read_bytes()) == pointer['sha256'], 'Staged source coverage missing/different')
        edges = {edge.get('id', str(index)): edge for index, edge in enumerate(spec['source_edges'])}
        require(len(edges) == len(spec['source_edges']), 'Duplicate staged source edge ID')
        source_coverage_api().verify_staged_gate(output, read_json(coverage_path), edges, composition, receipt['runtime'], inspection,
                                               packages, php=php or 'target')
    for edge in ([] if _candidate and not _closure else spec['source_edges']):
        # The shared typed gate closes class/function/constant/include targets.
        # Source provenance includes checked locked vendor and generated PHP too.
        require(edge['source']['path'] in inventory, 'Unknown staged source edge input')
        require(edge['source']['sha256'] == inventory[edge['source']['path']], 'Stale dependency edge')
        require(edge['load_stage'] in {'declaration', 'boot', 'active_resolution', 'inert_body'}, 'Unknown load stage')
        if edge['load_stage'] == 'inert_body':
            require(all(edge.get(k) for k in ['seam_id', 'operation_id', 'admission_record_ids', 'proof']), 'Unproven inert body admission')
            require(all(k in composition['records'] for k in edge['admission_record_ids']), 'Missing inert admission record')
            proof = edge['proof']
            require(isinstance(proof, dict) and proof.get('path') and proof.get('sha256'), 'Missing concrete admission proof')
            require(proof['path'] in inventory and digest((output / safe_relative(proof['path'])).read_bytes()) == proof['sha256'], 'Inert admission proof drift')
    return {'runtime': receipt['runtime'], 'artifact_sha256': digest((output / 'artifact.json').read_bytes()),
        'files': len(inventory), 'packages': len(packages), 'status': 'quarantined_integrity_only_source_pending' if _candidate else 'materialized_source_verified',
        'runtime_composition_proof': 'required_separately', 'image_layers_proof': 'D3_pending'}


def promote(output, coverage_path, proof_inputs_path, composer=None, php='target'):
    """Attach JSON to a quarantine; publish schema 1 only after full closure succeeds."""
    verify(output, composer, php, _candidate=True)
    receipt = read_json(output / 'artifact.json')
    spec = read_json(output / 'runtime/source.json')
    coverage_bytes = local(coverage_path).read_bytes()
    # No executable evidence may be added: these fixed destinations are inert JSON only.
    json.loads(coverage_bytes)
    proof_inputs = read_json(local(proof_inputs_path)) if proof_inputs_path else {}
    required = {edge['id'] for edge in spec['source_edges'] if edge['load_stage'] == 'inert_body'}
    require(set(proof_inputs) == required, 'Exact inert proof inputs required')
    for edge in spec['source_edges']:
        if edge['load_stage'] != 'inert_body':
            continue
        pointer = proof_inputs[edge['id']]
        require(isinstance(pointer, dict) and set(pointer) == {'path', 'sha256'}, 'Exact immutable proof input required')
        data = local(pointer['path']).read_bytes()
        require(digest(data) == pointer['sha256'], 'Pinned promotion proof hash differs')
        json.loads(data)
        destination = 'runtime/admission-proofs/' + pointer['sha256'] + '.json'
        (output / destination).parent.mkdir(parents=True, exist_ok=True)
        (output / destination).write_bytes(data)
        edge['proof'] = {'path': destination, 'sha256': pointer['sha256']}
    (output / 'runtime/source-coverage.json').write_bytes(coverage_bytes)
    spec['source_edges_coverage'] = {'path': 'runtime/source-coverage.json', 'sha256': digest(coverage_bytes)}
    spec['source_edges_status'] = 'accepted'
    write_json(output / 'runtime/source.json', spec)
    receipt['files'] = file_inventory(output)
    receipt['files'].pop('artifact.json', None)
    write_json(output / 'artifact.json', receipt)
    # Failure leaves schema 0. The ordinary verifier/preflight cannot consume it.
    result = verify(output, composer, php, _candidate=True, _closure=True)
    receipt['schema_version'] = 1
    receipt['source_gate_state'] = 'accepted'
    temporary = output / '.promotion-receipt'
    write_json(temporary, receipt)
    os.replace(temporary, output / 'artifact.json')
    return dict(result, status='materialized_source_verified', artifact_sha256=digest((output / 'artifact.json').read_bytes()))


def retained_snapshot():
    directory = local('storage/hybrid/artifact-tooling', exists=False)
    directory.mkdir(parents=True, exist_ok=True)
    index = directory / ('index-' + str(os.getpid()))
    require(not index.exists(), 'Snapshot index already exists')
    env = dict(os.environ, GIT_INDEX_FILE=str(index))
    try:
        git('read-tree', 'HEAD', env=env)
        paths = ['app', 'Modules', 'bootstrap', 'config', 'routes', 'public/index.php', 'artisan', 'composer.json', 'composer.lock',
                 'architecture', 'scripts/hybrid', 'docker']
        if (ROOT / 'packages').exists():
            paths.append('packages')
        git('add', '--', *paths, env=env)
        tree = git('write-tree', env=env).decode().strip()
        rev = git('commit-tree', tree, '-p', 'HEAD', '-m', 'build: closed owner artifact input snapshot', env=env).decode().strip()
        git('update-ref', 'refs/edufy/hybrid-artifacts/' + rev, rev)
        return rev
    finally:
        index.unlink(missing_ok=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('command', choices=['refresh-manifest', 'snapshot', 'snapshot-packages', 'prepare', 'candidate', 'promote', 'verify', 'verify-candidate', 'matrix', 'check'])
    parser.add_argument('--revision')
    parser.add_argument('--runtime')
    parser.add_argument('--package-inputs')
    parser.add_argument('--output')
    parser.add_argument('--artifact')
    parser.add_argument('--coverage')
    parser.add_argument('--proof-inputs')
    parser.add_argument('--composer', default=shutil.which('composer'))
    parser.add_argument('--php', default='target', help='Pinned target container (default) or an explicit compatible PHP executable')
    args = parser.parse_args()
    require(Path(git('rev-parse', '--show-toplevel').decode().strip()) == ROOT, 'Unexpected project root')
    if args.command == 'refresh-manifest':
        return refresh_manifest()
    if args.command == 'snapshot':
        print(retained_snapshot())
        return
    if args.command in {'verify', 'verify-candidate'}:
        print(canonical(verify(local(args.artifact), args.composer, args.php, _candidate=args.command == 'verify-candidate')).decode())
        return
    if args.command == 'promote':
        require(args.coverage is not None, 'Promotion requires immutable coverage JSON')
        print(canonical(promote(local(args.artifact), args.coverage, args.proof_inputs, args.composer, args.php)).decode())
        return
    rev = revision(args.revision)
    if args.command == 'snapshot-packages':
        return snapshot_packages(rev, local(args.output, exists=False))
    if args.command == 'check':
        manifests = {name: document(rev, name) for name in INPUT_MANIFESTS}
        require(set(manifests['artifacts']['profiles']) == {p['id'] for p in manifests['profiles']['profiles']}, 'Artifact profile set mismatch')
        require(all(p.get('source_edges_status') == 'accepted' for p in manifests['artifacts']['profiles'].values()), 'Source/admission attribution pending')
        print(canonical({'revision': rev, 'profiles': len(manifests['artifacts']['profiles'])}).decode())
        return
    inputs = local(args.package_inputs)
    output = local(args.output, exists=False)
    runtimes = [args.runtime] if args.command in {'prepare', 'candidate'} else list(document(rev, 'artifacts')['profiles'])
    results = [prepare(rev, runtime, inputs, output if args.command in {'prepare', 'candidate'} else output / runtime, args.composer, args.php,
                       candidate=args.command == 'candidate') for runtime in runtimes]
    print(canonical(results).decode())


if __name__ == '__main__':
    try:
        main()
    except (ValueError, KeyError, OSError, subprocess.CalledProcessError) as error:
        print(str(error), file=sys.stderr)
        sys.exit(1)

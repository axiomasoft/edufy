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
        for profile in projected.get('profiles', {}).values():
            for process in profile.get('processes', {}).values():
                process.pop('di_admission', None)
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
                original = entry.get('original_source', {}).get('path')
                if original and original != entry['source']['path']:
                    # The canonical header replaces its byte-identical owner copy.
                    # One FQN has one physical declaration in the owner classmap.
                    original_path = local(original, exists=False)
                    canonical_path = local(entry['source']['path'])
                    if original_path.exists():
                        require(original_path.read_bytes() == canonical_path.read_bytes(),
                                'Canonical contract differs from original header: ' + entry['class'])
                    sources.pop(original, None)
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


def _target_container(value, container, service, image_config, project, *, created):
    """Validate actual Docker state, independently of the rendered service."""
    require(value['Id'] == container and value['Image'] == service['image'], 'Actual tooling ID/image differs')
    config, host, state = value['Config'], value['HostConfig'], value['State']
    require(config['Image'] == service['image'] and config['Entrypoint'] == ['php']
            and config['Cmd'] == service['command'] and value['Path'] == 'php'
            and value['Args'] == service['command'], 'Actual tooling executable/argv differs')
    require(config['User'] == service['user'] and config['WorkingDir'] == '/app'
            and not config.get('Tty') and not config.get('OpenStdin'), 'Actual tooling user/workdir differs')
    expected_env = dict(item.split('=', 1) for item in image_config['Env'])
    expected_env.update(service['environment'])
    actual_env = config['Env']
    require(len(actual_env) == len(expected_env)
            and dict(item.split('=', 1) for item in actual_env) == expected_env, 'Actual tooling environment differs')
    require(config.get('Healthcheck', {}).get('Test') == ['NONE'], 'Actual tooling healthcheck is executable')
    labels = config.get('Labels', {})
    require(labels.get('com.docker.compose.project') == project
            and labels.get('com.docker.compose.service') == 'tooling'
            and labels.get('com.docker.compose.container-number') == '1'
            and labels.get('net.edufy.purpose') == 'hybrid-a2-tooling', 'Actual tooling ownership differs')
    require(host['NetworkMode'] == 'none' and host['ReadonlyRootfs'] is True
            and not host.get('PortBindings') and not host.get('PublishAllPorts')
            and not host.get('Privileged'), 'Unsafe actual tooling network/rootfs/ports')
    for key in ('CapAdd', 'Devices', 'DeviceRequests', 'DeviceCgroupRules', 'VolumesFrom',
                'Links', 'ExtraHosts', 'GroupAdd', 'SecurityOpt', 'Dns', 'DnsOptions', 'DnsSearch'):
        require(not host.get(key), 'Unsafe actual tooling host option: ' + key)
    require(host.get('PidMode', '') == '' and host.get('IpcMode') == 'private'
            and host.get('UTSMode', '') == '' and host.get('Runtime') == 'runc'
            and host.get('RestartPolicy', {}).get('Name') == 'no'
            and not host.get('AutoRemove') and host.get('Tmpfs') == {'/tmp': 'mode=1777'},
            'Unsafe actual tooling namespaces/restart/tmpfs')
    want = sorted((m['type'], m['source'], m['target'], bool(m.get('read_only'))) for m in service['volumes'])
    got = sorted((m['Type'], m['Source'], m['Destination'], not m['RW']) for m in value['Mounts'])
    require(got == want and all(m.get('Propagation') == 'rprivate' for m in value['Mounts']),
            'Actual tooling mounts differ')
    require(set(value['NetworkSettings']['Networks']) == {'none'}
            and not any(value['NetworkSettings'].get('Ports', {}).values()), 'Actual tooling published network differs')
    require(not state['Running'] and not state['Paused'] and not state['Restarting']
            and not state['Dead'] and state['Pid'] == 0, 'Unexpected actual tooling state')
    if created:
        require(state['Status'] == 'created' and state['StartedAt'] == '0001-01-01T00:00:00Z'
                and state['ExitCode'] == 0, 'Tooling executed before validation')
    else:
        require(state['Status'] == 'exited' and isinstance(state['ExitCode'], int)
                and not state.get('Error') and not state['OOMKilled'], 'Tooling did not finish normally')


def target_php(command, writable_root, extra_env=None, *, readonly_inputs=()):
    """Create, authenticate, execute and remove one bounded pinned PHP container."""
    require(isinstance(command, list) and command and all(isinstance(arg, str) for arg in command), 'PHP argv list required')
    extra_env = {} if extra_env is None else extra_env
    require(isinstance(extra_env, dict) and all(isinstance(k, str) and isinstance(v, str) for k, v in extra_env.items()),
            'String environment required')
    require(set(extra_env) <= {'APP_RUNTIME', 'APP_PROCESS'}, 'Unadmitted tooling environment')
    output = local(writable_root)
    require(output.is_dir() and output.is_relative_to(ROOT / 'storage/hybrid')
            and len(output.relative_to(ROOT / 'storage/hybrid').parts) >= 1, 'Target tooling needs a bounded task output')
    file_inventory(output)
    readonly = [local(path) for path in readonly_inputs]
    require(len(set(readonly)) == len(readonly), 'Duplicate readonly tooling input')
    for path in readonly:
        require(path != output and path.is_relative_to(output) and (path.is_file() or path.is_dir()),
                'Readonly tooling input must be regular and inside owned output')
        require(not any(path != other and (path.is_relative_to(other) or other.is_relative_to(path)) for other in readonly),
                'Overlapping readonly tooling inputs')
        if path.is_dir(): file_inventory(path)
    recipe = local('docker/compose.hybrid-tooling.yaml')
    require(digest(recipe.read_bytes()) == '9d6158f06ecec25b34597135257bed2e1f3e0ba90f4b4725796e8d443ec25866',
            'Fixed tooling recipe differs')
    control = local('storage/hybrid/a2-tooling', exists=False)
    control.mkdir(parents=True, exist_ok=True)
    require(not output.is_relative_to(control) and not control.is_relative_to(output), 'Tooling output/control overlap')
    invocation = control / ('invocation-' + uuid.uuid4().hex[:12])
    invocation.mkdir()
    for name in ('composer-home', 'composer-cache'): (invocation / name).mkdir()
    target_path = lambda p: '/app/' + local(p).relative_to(ROOT).as_posix()
    translate = lambda arg: '/app' if arg == str(ROOT) else arg.replace(str(ROOT) + '/', '/app/')
    argv = [translate(arg) for arg in command]
    project = 'edufy_hybrid_a2_' + invocation.name.replace('-', '_')
    image = 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
    service = {'image': image, 'pull_policy': 'never', 'network_mode': 'none',
        'user': str(os.getuid()) + ':' + str(os.getgid()), 'working_dir': '/app', 'read_only': True,
        'entrypoint': ['php'], 'command': argv, 'healthcheck': {'disable': True},
        'labels': {'net.edufy.purpose': 'hybrid-a2-tooling'},
        'environment': {'APP_ENV': 'testing', 'COMPOSER_DISABLE_NETWORK': '1',
            'COMPOSER_HOME': '/app/storage/hybrid/a2-tooling/composer-home',
            'COMPOSER_CACHE_DIR': '/app/storage/hybrid/a2-tooling/composer-cache',
            **{key: translate(value) for key, value in extra_env.items()}},
        'volumes': [{'type': 'bind', 'source': str(ROOT), 'target': '/app', 'read_only': True},
            {'type': 'bind', 'source': str(invocation), 'target': '/app/storage/hybrid/a2-tooling', 'read_only': True},
            {'type': 'bind', 'source': str(invocation / 'composer-home'), 'target': '/app/storage/hybrid/a2-tooling/composer-home'},
            {'type': 'bind', 'source': str(invocation / 'composer-cache'), 'target': '/app/storage/hybrid/a2-tooling/composer-cache'},
            {'type': 'bind', 'source': str(output), 'target': target_path(output)}]
            + [{'type': 'bind', 'source': str(path), 'target': target_path(path), 'read_only': True} for path in readonly],
        'tmpfs': ['/tmp:mode=1777']}
    expected = {'name': project, 'services': {'tooling': service}}
    # A self-contained authenticated contract avoids re-reading a mutable recipe at create/down.
    literal = json.loads(json.dumps(expected).replace('$', '$$'))
    write_json(invocation / 'compose.json', literal)
    env = {key: value for key, value in os.environ.items() if key in {'PATH', 'HOME', 'DOCKER_HOST', 'DOCKER_CONTEXT', 'DOCKER_CONFIG', 'XDG_RUNTIME_DIR'}}
    compose = ['docker', 'compose', '--env-file', '/dev/null', '-p', project, '-f', str(invocation / 'compose.json')]
    commands = []
    def run(args, *, check=False):
        result = subprocess.run(args, env=env, text=True, capture_output=True)
        commands.append({'argv': args, 'exit': result.returncode, 'stdout_sha256': digest(result.stdout.encode()),
                         'stderr_sha256': digest(result.stderr.encode())})
        write_json(invocation / 'commands.json', commands)
        if check: require(result.returncode == 0, 'Target tooling command failed: ' + result.stderr[-1000:])
        return result
    def owned_id():
        value = run(compose + ['ps', '-a', '-q', 'tooling'], check=True).stdout.strip()
        require(not value or re.fullmatch('[0-9a-f]{64}', value), 'Expected exactly one owned tooling container')
        return value
    def inspect(container, name):
        value = run(['docker', 'inspect', container], check=True)
        (invocation / name).write_text(value.stdout)
        values = json.loads(value.stdout)
        require(len(values) == 1, 'Expected exactly one actual tooling inspection')
        return values[0]
    container = None
    create_attempted = False
    try:
        rendered = run(compose + ['config', '--format', 'json', '--no-interpolate'], check=True)
        (invocation / 'rendered-config.json').write_text(rendered.stdout)
        require(json.loads(rendered.stdout) == literal, 'Rendered tooling contract differs')
        image_result = run(['docker', 'image', 'inspect', image], check=True)
        (invocation / 'image-inspect.json').write_text(image_result.stdout)
        images = json.loads(image_result.stdout)
        require(len(images) == 1 and images[0]['Id'] == image, 'Pinned tooling image differs')
        require(not owned_id(), 'Tooling project is not fresh')
        create_attempted = True
        made = run(compose + ['create', '--no-build', '--pull', 'never', 'tooling'])
        container = owned_id()
        require(made.returncode == 0 and container, 'Target tooling create failed')
        before = inspect(container, 'before-inspect.json')
        _target_container(before, container, service, images[0]['Config'], project, created=True)
        run(['docker', 'start', '--attach', container])
        after = inspect(container, 'after-inspect.json')
        _target_container(after, container, service, images[0]['Config'], project, created=False)
        require(before['Config'] == after['Config'] and before['Mounts'] == after['Mounts'], 'Tooling configuration changed during execution')
        logs = run(['docker', 'logs', container], check=True)
        (invocation / 'output.log').write_text(logs.stdout + logs.stderr)
        write_json(invocation / 'execution.json', {'container': container, 'exit': after['State']['ExitCode'], 'pre_start_validated': True})
        return subprocess.CompletedProcess(compose, after['State']['ExitCode'], logs.stdout, logs.stderr)
    finally:
        if create_attempted:
            # Creation can fail after making a container; discover only this exact project.
            try:
                if not container: container = owned_id()
            finally:
                # Even an ID lookup failure must not skip this owned project cleanup.
                cleanup = run(compose + ['down'])
                (invocation / 'cleanup.log').write_text(cleanup.stdout + cleanup.stderr)
                if container:
                    absent = run(['docker', 'inspect', container])
                    if absent.returncode == 0:
                        run(['docker', 'rm', '--force', container], check=True)
                        absent = run(['docker', 'inspect', container])
                    (invocation / 'absence.log').write_text(absent.stdout + absent.stderr)
                    require(absent.returncode != 0 and ('no such object: ' + container) in absent.stderr.lower(),
                            'Exact tooling container cleanup absence unproven')
                require(not owned_id(), 'Owned tooling project cleanup incomplete')
                write_json(invocation / 'cleanup.json', {'container': container, 'absent': True, 'compose_down_exit': cleanup.returncode})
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



_DI_ANALYSES = {}


def derive_di_metadata(root, rev, composition):
    """Derive sidecar and policies from actual immutable PHP; never load product PHP."""
    import copy
    import composition as compiler
    api = compiler.di_api()
    recipe_raw = committed(rev, api.RECIPE_PATH)
    recipe_path = root / api.RECIPE_PATH
    require(recipe_path.read_bytes() == recipe_raw, 'Committed DI recipes differ')
    recipes = json.loads(recipe_raw)
    require(len(recipes['recipes']) == 18 and sum(r['replaces'] is not None for r in recipes['recipes']) == 2,
            'Exact18 recipes/two replacements required')
    inventory = {path: value for path, value in file_inventory(root).items() if path.endswith('.php')}
    tools = {name: digest((ROOT / 'scripts/hybrid' / name).read_bytes()) for name in
             ['source-scan.php', 'source-di.php', 'source-symbols.php', 'source-di.py', 'source-di.schema.json']}
    key = digest(canonical({'files': inventory, 'tools': tools, 'recipes': digest(recipe_raw), 'records': composition['records']}))
    if key not in _DI_ANALYSES:
        analysis = api.scan_inputs(root, inventory, records=composition['records'])
        api.validate_recipes(recipes, analysis)
        _DI_ANALYSES[key] = analysis
    analysis = _DI_ANALYSES[key]
    audit_raw = api.audit_bytes(analysis['di'])
    compiled = copy.deepcopy(composition)
    for runtime, profile in compiled['profiles'].items():
        for role, process in profile['processes'].items():
            selected = {'runtime': runtime, 'role': role, 'process': process,
                        'records': {key: compiled['records'][key] for key in process['records']}}
            policy = api.derive_role_policy(analysis, selected, recipes)
            process['di_admission'] = {'schema_version': 1,
                'audit': {'path': 'runtime/di-admission.json', 'sha256': digest(audit_raw)},
                'policy_sha256': digest(canonical(policy)), 'recipes_sha256': digest(recipe_raw)}
    return compiled, audit_raw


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
    recipe_path = output / 'architecture/composition/runtime-di-bindings.json'
    recipe_path.parent.mkdir(parents=True, exist_ok=True)
    recipe_path.write_bytes(committed(rev, 'architecture/composition/runtime-di-bindings.json'))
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
    composition, audit_raw = derive_di_metadata(output, rev, composition)
    write_json(output / 'runtime/composition.json', composition)
    (output / 'runtime/di-admission.json').write_bytes(audit_raw)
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


def _verify_build_integrity(output, composer=None, php=None, *, _candidate=False, _inspection=None):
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
    if (output / 'architecture/composition/runtime-di-bindings.json').is_file():
        derived, audit_raw = derive_di_metadata(output, receipt['revision'], composition)
        require(derived == composition and (output / 'runtime/di-admission.json').read_bytes() == audit_raw,
                'Actual AST-derived DI metadata differs')
    else:
        require(_candidate, 'Accepted artifact omitted DI recipes/audit')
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
    inspection = _inspection if _inspection is not None else invoke_projection('inspect', output / 'artifact.json', output, composer or shutil.which('composer'), php or 'target')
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
    return receipt, inventory, composition, spec, packages, inspection


def verify(output, composer=None, php=None, *, _candidate=False, _closure=False):
    receipt, inventory, composition, spec, packages, inspection = _verify_build_integrity(
        output, composer, php, _candidate=_candidate)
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


# Proposed extension; composed into artifacts.py in memory by make-patch.py.
_BUILD_SUBJECT_EPOCH = object()
_BUILD_SUBJECTS = {}
_BUILD_REPLAY_ROOT = 'storage/hybrid/build-subject-provenance-correction/replays'


def _replay_projection(mode, input_path, output, writable_root, readonly_inputs):
    result = target_php([str(ROOT / 'scripts/hybrid/composer-projection.php'), '--mode', mode,
        '--project', str(ROOT), '--input', str(input_path), '--output', str(output),
        '--composer', '/usr/bin/composer'], writable_root, {}, readonly_inputs=readonly_inputs)
    require(result.returncode == 0, 'Build provenance Composer replay failed: ' + result.stderr[-1000:])
    payload = json.loads(next(line for line in reversed(result.stdout.splitlines()) if line.startswith('{')))
    payload['target_image'] = 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
    return payload


def verified_build_subject(root, *, php='target'):
    """Private current-epoch integrity subject; grants no source/launch acceptance."""
    from types import MappingProxyType
    require(php == 'target', 'Build provenance requires pinned target tooling')
    root = local(root)
    receipt_bytes = (root / 'artifact.json').read_bytes()
    receipt = json.loads(receipt_bytes)
    schema = receipt.get('schema_version')
    require(type(schema) is int and schema in {0, 1}, 'Build subject schema')
    require(receipt.get('source_gate_state') == ('quarantined' if schema == 0 else 'accepted'), 'Build subject gate state')
    inventory = file_inventory(root)
    inventory.pop('artifact.json')
    require(inventory == receipt['files'], 'Artifact file inventory mismatch (extra, missing or changed file)')
    rev = revision(receipt['revision'])
    manifests = {name: document(rev, name) for name in INPUT_MANIFESTS}
    runtime = receipt['runtime']
    require(runtime in manifests['artifacts']['profiles'], 'Unknown build runtime')
    expected = manifests['artifacts']['profiles'][runtime]
    spec = read_json(root / 'runtime/source.json')
    require(build_projection('source', spec) == build_projection('source', expected), 'Committed source manifest differs')
    composition = selected_composition(manifests['composition'], runtime)
    require(build_projection('composition', read_json(root / 'runtime/composition.json')) == build_projection('composition', composition),
            'Committed process composition differs')
    recipe_raw = committed(rev, 'architecture/composition/runtime-di-bindings.json')
    require((root / 'architecture/composition/runtime-di-bindings.json').read_bytes() == recipe_raw,
            'Committed DI recipe bytes differ')
    profile = next((p for p in manifests['profiles']['profiles'] if p['id'] == runtime), None)
    require(profile and expected['modules'] == profile['modules'], 'Committed runtime module ownership differs')
    roles = profile['process_roles']
    require(isinstance(roles, list) and all(isinstance(role, str) for role in roles)
        and len(set(roles)) == len(roles) and set(roles) == set(composition['profiles'][runtime]['processes']),
        'Committed process pair drift')
    require(receipt.get('allowed_processes') == roles, 'Committed allowed processes differ')
    require(set(receipt['process_composition_sha256']) == set(roles), 'Process hash role set differs')
    require(set(receipt['input_manifest_sha256']) == set(INPUT_MANIFESTS), 'Build input manifest keys')
    for name, value in manifests.items():
        require(receipt['input_manifest_sha256'][name] == digest(canonical(build_projection(name, value))),
                'Committed build input manifest differs: ' + name)
    contracts = {'schema_version': 1, 'contracts': [c for c in contracts_entries(manifests['contracts']) if runtime in c['consumers']]}
    require(read_json(root / 'runtime/contracts.json') == contracts, 'Committed contract provenance differs')
    require(receipt['root_lock_sha256'] == digest(committed(rev, 'composer.lock')), 'Committed root lock differs')
    require((ROOT / 'scripts/hybrid/composer-projection.php').read_bytes() == committed(rev, 'scripts/hybrid/composer-projection.php'),
            'Committed Composer projection tool differs')
    source_bytes = {}
    for source in expected['source_files']:
        path = str(safe_relative(source['path']))
        require(path not in source_bytes, 'Duplicate committed source path')
        data = committed(rev, path)
        require(digest(data) == source['sha256'] and inventory.get(path) == source['sha256'], 'Committed source bytes differ: ' + path)
        source_bytes[path] = data
    packages_doc = read_json(root / 'runtime/packages.json')
    packages = packages_doc['packages']
    replay_base = local(_BUILD_REPLAY_ROOT, exists=False)
    replay_base.mkdir(parents=True, exist_ok=True)
    work = replay_base / ('replay-' + uuid.uuid4().hex)
    work.mkdir()
    try:
        original = work / 'original'
        plan_root = work / 'plan'
        fresh = work / 'build'
        for directory in (original, plan_root, fresh): directory.mkdir()
        for filename in ('composer.json', 'composer.lock'):
            (original / filename).write_bytes(committed(rev, filename))
        classmap = [s['path'] for s in expected['source_files'] if s['path'].endswith('.php')
            and s['kind'] in {'owner', 'technical', 'contract'} and not s['path'].startswith(('bootstrap/', 'config/'))]
        recipe = {'runtime': runtime, 'revision': rev,
            'lock': (original / 'composer.lock').relative_to(ROOT).as_posix(),
            'composer_json': (original / 'composer.json').relative_to(ROOT).as_posix(),
            'roots': expected['package_roots'], 'satisfiers': expected['satisfiers'], 'autoload': {'classmap': classmap},
            'suffix': digest(canonical({'runtime': runtime, 'revision': rev, 'spec': build_projection('source', expected)}))[:32]}
        write_json(original / 'input.json', recipe)
        plan = _replay_projection('plan', original / 'input.json', plan_root, work, [original])
        selected = {p['name']: p for p in plan['packages']}
        require(set(packages) == set(selected), 'Fresh Composer package closure differs')
        require(packages_doc.get('edges') == plan['edges'], 'Fresh Composer dependency edges differ')
        for filename in ('composer.json', 'composer.lock'):
            require((root / filename).read_bytes() == (plan_root / filename).read_bytes(), 'Fresh projected ' + filename + ' differs')
            shutil.copyfile(plan_root / filename, fresh / filename)
        for path, data in source_bytes.items():
            target = fresh / path
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(data)
        recipe_path = fresh / 'architecture/composition/runtime-di-bindings.json'
        recipe_path.parent.mkdir(parents=True, exist_ok=True)
        recipe_path.write_bytes(recipe_raw)
        package_catalog = {p['composer_name']: p for p in manifests['packages']['packages'] if p['availability'] == 'installed'}
        readonly = [fresh / path for path in source_bytes] + [fresh / 'composer.json', fresh / 'composer.lock', plan_root]
        for name, record in selected.items():
            require(runtime in package_catalog[name]['consumer_profiles'], 'Package not admitted for runtime: ' + name)
            pin = manifests['artifacts']['package_inputs']['packages'][name]
            require(packages[name]['record_sha256'] == digest(canonical(record))
                and {key: packages[name][key] for key in ('record_sha256', 'tree_sha256')} == pin,
                'Committed package provenance differs: ' + name)
            package_root = local(root / 'vendor' / name)
            require(tree_sha256(package_root) == pin['tree_sha256'], 'Committed package bytes differ: ' + name)
            require(file_inventory(package_root) == packages[name]['files'], 'Package file inventory differs: ' + name)
            destination = fresh / 'vendor' / name
            shutil.copytree(package_root, destination)
            require(tree_sha256(destination) == pin['tree_sha256'], 'Copied immutable package bytes differ: ' + name)
            readonly.append(destination)
        # Composer scans files only; fresh locked bytes are mounted RO. No candidate generated PHP is loaded.
        immutable_files = file_inventory(fresh)
        tooling = _replay_projection('finalize', plan_root / 'projection.json', fresh, work, readonly)
        require(receipt['toolchain'] == tooling, 'Fresh Composer toolchain differs')
        generated = lambda inv: {p: h for p, h in inv.items() if p == 'vendor/autoload.php' or p.startswith('vendor/composer/')}
        fresh_inventory = file_inventory(fresh)
        require(all(fresh_inventory.get(path) == value for path, value in immutable_files.items()),
                'Immutable Composer input changed during replay')
        fresh_generated = generated(fresh_inventory)
        require(generated(inventory) == fresh_generated, 'Fresh Composer generated bytes differ')
        derived_composition, audit_raw = derive_di_metadata(fresh, rev, composition)
        require(read_json(root / 'runtime/composition.json') == derived_composition
            and (root / 'runtime/di-admission.json').read_bytes() == audit_raw,
            'Fresh AST-derived DI admission differs')
        # Inspection loads only trusted freshly generated metadata, after the raw equality check.
        inspection = _replay_projection('inspect', original / 'input.json', fresh, work, [fresh, original])
        checked = _verify_build_integrity(root, None, php, _candidate=schema == 0, _inspection=inspection)
        require(checked[1] == inventory and (root / 'artifact.json').read_bytes() == receipt_bytes,
                'Build changed during provenance replay')
        final_inventory = file_inventory(root)
        final_inventory.pop('artifact.json')
        require(final_inventory == inventory, 'Build changed during provenance replay')
        data = canonical({'revision': rev, 'runtime': runtime, 'allowed_processes': roles,
            'source_manifest_sha256': receipt['source_sha256'], 'root_lock_sha256': receipt['root_lock_sha256'],
            'projected_lock_sha256': receipt['projected_lock_sha256'], 'projected_root_sha256': inventory['composer.json'],
            'packages_sha256': receipt['packages_sha256'], 'edges_sha256': digest(canonical(plan['edges'])),
            'autoload_sha256': digest(canonical(fresh_generated)), 'toolchain_sha256': digest(canonical(tooling)),
            'process_composition_sha256': receipt['process_composition_sha256'],
            'classmap_sha256': digest(canonical(inspection['classmap'])), 'inventory_sha256': digest(canonical(inventory)),
            'artifact_sha256': digest(receipt_bytes)})
        subject = MappingProxyType({'root': root, 'data': data, 'classmap': canonical(inspection['classmap']),
            'inventory': canonical(inventory), 'allowed_processes': canonical(roles), 'epoch': _BUILD_SUBJECT_EPOCH})
        _BUILD_SUBJECTS[id(subject)] = subject
        return subject
    finally:
        shutil.rmtree(work)


def assert_current_build_subject(subject, *, php='target'):
    require(_BUILD_SUBJECTS.get(id(subject)) is subject and subject['epoch'] is _BUILD_SUBJECT_EPOCH,
            'Foreign or stale build subject')
    current = verified_build_subject(subject['root'], php=php)
    require(current['data'] == subject['data'] and current['classmap'] == subject['classmap']
        and current['inventory'] == subject['inventory'] and current['allowed_processes'] == subject['allowed_processes'],
        'Current build subject differs')
    return current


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

#!/usr/bin/env python3
"""Build only the leased source-free candidate. No startup acceptance or product execution."""
import argparse
import gzip
import hashlib
import importlib.util
import io
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import tarfile
import time
import urllib.request

ROOT = Path('/home/vostrikov/projects/edufy')
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
ACQUISITION_ART = PLAN / 'artifacts/A2/native-sourcefree-build-implementation'
ART = PLAN / 'artifacts/A2/native-sourcefree-build-final'
SCRATCH = ROOT / 'storage/hybrid/native-sourcefree-build-20261009-6b4a7d'
BUILDER = 'edufy-native-authority-a2-20261009-6b4a7d'
REVIEWED = PLAN / 'artifacts/A2/native-startup-authority-whitelist-correction'
PINS = {'prepare-context.py': '284583db32a2fc696f77ece53f71f04b0e26428994918a8486b906aa7ab2fcde',
        'Dockerfile.proposed': '96d3d2f91a6dea255be5c742100745a485abf2d6015e22d311c67fca65ff23c0',
        'build-extensions.sh': '5d86b2320ae1244d802496f45a9f2c7f68a880085f2b46575da9487b7a134cce'}
INRELEASE = '98b25b5cd185c59d34aa6e4c3e9b5b8f01bbe9d104fe2dcfbcd30dc0a14a59ed'
BASE = '7004a596b6f59aca4b385ef8b3727964a7275f2482725f292ef47a57ed0c6c82'
ACQUISITION_LOCK_SHA = '034dae6dd5ec974072853b955c4b9da665520836110ae24b6eb22c7becc5760d'
ACQUISITION_MANIFEST = '645765e56aa072b735e9cdc61f202cc103ae341e718536c423b38b2e9caa6225'
ACQUISITION_CONFIG = 'c2783fa6355d390c72697496e5e305d51ed4496f48537dd8823744ae71786633'
ACQUISITION_INDEX = '725a23570e17e35ea4768d3bdd900ad8b06cb7309eec17944bf473b5dbf1fd68'
ACQUISITION_CONTEXT_SHA = '89e4c170915d728a4d4b53a6267c7d94bc786df6f6a8a2a2bdd4624f5c23ca6c'
BUILDER_RECEIPT_SHA = 'e86d53562aadb0cbabddcbc389928f8451a787275d1e27a8a3561c63a9d50b11'
BUILDKIT_MANIFEST = '3eea2ed5d1766c44eb4740853abf56ba85ad40b2c8d4a22e047cbacf15f463c8'
BUILDKIT_CONFIG = '7aa9c01694e3204e29894f401b1a6e65b4d117471dff40a1e240a6bb53d6a0e2'
BUILDER_CONTAINER = '7c573a8f2eac76a6994c4292da59ed6dcd2f9679476a30e870caba65b0f718f2'
BUILDER_VOLUME = 'buildx_buildkit_edufy-native-authority-a2-20261009-6b4a7d0_state'
MODULES = 'bcmath exif gd intl pcntl pdo_mysql pdo_pgsql pgsql sockets zip redis'.split()
RECIPE = ROOT / 'docker/php/Dockerfile.cli-authority'
ORIGINAL_RECIPE = ACQUISITION_ART / 'frozen-source/docker/php/Dockerfile.cli-authority'
ORIGINAL_RECIPE_SHA = '86c4c557e493ea31c82bede9f49c47c110f56a500471f7d6f6c3e95bc422a78b'
FRONTEND_CONTEXT = SCRATCH / 'frontend/build-context'
FRONTEND_PROBE = SCRATCH / 'acquisition-import-probe'
FRONTEND_INPUT = 'acquisition-input=oci-layout://' + str(SCRATCH / 'acquisition/oci') + '@sha256:' + ACQUISITION_MANIFEST
ENV = {'PATH': '/usr/bin:/bin', 'HOME': str(SCRATCH / 'home'),
       'DOCKER_CONFIG': str(SCRATCH / 'docker-config'), 'BUILDX_CONFIG': str(SCRATCH / 'buildx'),
       'TMPDIR': str(SCRATCH / 'tmp'), 'LC_ALL': 'C', 'BUILDX_METADATA_PROVENANCE': 'max'}


def sha(raw):
    return hashlib.sha256(raw).hexdigest()


def parse_json(raw):
    def pairs(items):
        result = {}
        for key, value in items:
            if key in result:
                raise ValueError('duplicate JSON property')
            result[key] = value
        return result
    return json.loads(raw, object_pairs_hook=pairs)


def safe_directory(path):
    if not path.is_absolute() or '..' in path.parts:
        raise ValueError('unsafe directory')
    for item in [*reversed(path.parents), path]:
        if item.exists() or item.is_symlink():
            if not stat.S_ISDIR(item.lstat().st_mode):
                raise ValueError(f'not a real directory: {item}')


def read(path, digest=None):
    safe_directory(path.parent)
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as handle:
        if not stat.S_ISREG(os.fstat(handle.fileno()).st_mode):
            raise ValueError(f'not regular: {path}')
        raw = handle.read()
    if digest is not None and sha(raw) != digest:
        raise ValueError(f'hash mismatch: {path}')
    return raw


def owned(path):
    if not (path == ART or ART in path.parents or path == SCRATCH or SCRATCH in path.parents):
        raise ValueError('write outside lease')
    safe_directory(path.parent)
    return path


def write(path, raw):
    owned(path).parent.mkdir(parents=True, exist_ok=True)
    # No following a final symlink, including on repeated evidence writes.
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, 'wb') as handle:
        handle.write(raw.encode() if isinstance(raw, str) else raw)


def save(path, data):
    write(path, json.dumps(data, indent=2, sort_keys=True) + '\n')


def init():
    if Path.cwd() != ROOT:
        raise ValueError('wrong cwd')
    for path in [ART, SCRATCH, *[Path(ENV[k]) for k in ['HOME', 'DOCKER_CONFIG', 'BUILDX_CONFIG', 'TMPDIR']]]:
        owned(path)
        path.mkdir(parents=True, exist_ok=True, mode=0o700)
        safe_directory(path)
    if not (SCRATCH / 'docker-config/config.json').exists():
        save(SCRATCH / 'docker-config/config.json', {'auths': {}})


def command(label, argv, timeout=120, allow_failure=False):
    init()
    directory = ART / 'commands' / label
    if directory.exists():
        raise ValueError(f'command evidence already exists: {label}')
    owned(directory).mkdir(parents=True)
    record = {'argv': argv, 'cwd': str(ROOT), 'environment': ENV, 'started_at': time.time()}
    save(directory / 'command.json', record)
    with (directory / 'stdout').open('xb') as out, (directory / 'stderr').open('xb') as err:
        try:
            result = subprocess.run(argv, cwd=ROOT, env=ENV, stdout=out, stderr=err, timeout=timeout)
            code = result.returncode
        except subprocess.TimeoutExpired:
            code = 124
    record.update(exit_code=code, finished_at=time.time())
    record.update(stdout_sha256=sha(read(directory / 'stdout')), stderr_sha256=sha(read(directory / 'stderr')))
    save(directory / 'command.json', record)
    print(f'{label}: exit {code}', flush=True)
    if code and not allow_failure:
        raise ValueError(f'{label}: exit {code}; see {directory}')
    return code, read(directory / 'stdout')


def preparer():
    for name, digest in PINS.items():
        read(REVIEWED / name, digest)
    spec = importlib.util.spec_from_file_location('reviewed_context', REVIEWED / 'prepare-context.py')
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    module.SCRATCH = SCRATCH
    module.CONTEXT = SCRATCH / 'build-context'
    return module


def frontend_recipe():
    original = read(ORIGINAL_RECIPE, ORIGINAL_RECIPE_SHA)
    suffix = original.split(b'FROM acquisition AS native-build\n', 1)[1]
    return (b'# Immutable source-free acquisition OCI; confers no startup authority.\n'
            b'# build-native-authority.py binds acquisition-input to the verified local manifest.\n'
            b'FROM --platform=linux/amd64 acquisition-input AS acquisition-import\n\n'
            b'FROM acquisition-import AS native-build\n' + suffix)


def expected_files(original=False):
    files = preparer().expected_files()
    # The imported preparer reads its original correction directory. Verify the
    # bytes actually returned/consumed, not only the reviewed adjacent copy.
    if sha(files['inputs/build-extensions.sh']) != PINS['build-extensions.sh']:
        raise ValueError('consumed build-extensions.sh pin mismatch')
    files['Dockerfile'] = read(ORIGINAL_RECIPE, ORIGINAL_RECIPE_SHA) if original else read(RECIPE)
    if not original and files['Dockerfile'] != frontend_recipe():
        raise ValueError('frontend recipe differs from exact import plus reviewed native suffix')
    # Recreate the reviewed exact-file whitelist, including descendant denials.
    patterns = ['**', '!inputs/', 'inputs/**', '!inputs/conf.d/', 'inputs/conf.d/**']
    for name in ['.dockerignore', *sorted(n for n in files if n != '.dockerignore')]:
        patterns.extend(('!' + name, name + '/**'))
    files['.dockerignore'] = ('\n'.join(patterns) + '\n').encode()
    return files


def context(prepare=False, original=False):
    init()
    module = preparer()
    if not original:
        module.SCRATCH = FRONTEND_CONTEXT.parent
        module.CONTEXT = FRONTEND_CONTEXT
    files = expected_files(original)
    if prepare and not module.CONTEXT.exists():
        owned(module.CONTEXT.parent).mkdir(mode=0o700, parents=True, exist_ok=True)
        module.CONTEXT.mkdir(mode=0o700)
        for name, raw in sorted(files.items()):
            path = module.CONTEXT / name
            path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
            with path.open('xb') as handle:
                handle.write(raw)
    receipt = module.validate(path=module.CONTEXT, files=files)
    receipt['reviewed_pins'] = PINS
    receipt['product_build_performed'] = False
    return receipt


def registry(repository, reference, kind='manifests'):
    url = f'https://registry-1.docker.io/v2/{repository}/{kind}/{reference}'
    token_url = 'https://auth.docker.io/token?service=registry.docker.io&scope=repository:' + repository + ':pull'
    with urllib.request.urlopen(token_url, timeout=30) as response:
        token = json.load(response)['token']
    req = urllib.request.Request(url, headers={'Authorization': 'Bearer ' + token,
        'Accept': 'application/vnd.oci.image.index.v1+json,application/vnd.docker.distribution.manifest.list.v2+json,application/vnd.oci.image.manifest.v1+json,application/vnd.docker.distribution.manifest.v2+json'})
    with urllib.request.urlopen(req, timeout=45) as response:
        raw = response.read()
    if reference.startswith('sha256:') and sha(raw) != reference[7:]:
        raise ValueError('registry digest mismatch')
    return raw


def resolve_builder():
    init()
    # Explicit version from the official release, never a mutable fallback.
    index_raw = registry('moby/buildkit', 'v0.34.0')
    index = parse_json(index_raw)
    candidates = [m for m in index['manifests'] if m.get('platform', {}).get('os') == 'linux'
                  and m['platform'].get('architecture') == 'amd64']
    if len(candidates) != 1:
        raise ValueError('BuildKit platform ambiguity')
    descriptor = candidates[0]
    manifest_raw = registry('moby/buildkit', descriptor['digest'])
    manifest = json.loads(manifest_raw)
    config_raw = registry('moby/buildkit', manifest['config']['digest'], 'blobs')
    config = json.loads(config_raw)
    if config['architecture'] != 'amd64' or config['os'] != 'linux':
        raise ValueError('BuildKit config platform')
    for name, raw in [('index.json', index_raw), ('manifest.json', manifest_raw), ('config.json', config_raw)]:
        write(ART / 'builder-registry' / name, raw)
    receipt = {'image': 'moby/buildkit@' + descriptor['digest'], 'index_sha256': sha(index_raw),
               'manifest_sha256': sha(manifest_raw), 'config_sha256': sha(config_raw),
               'platform': 'linux/amd64', 'release': 'https://github.com/moby/buildkit/releases/tag/v0.34.0'}
    save(ART / 'builder-registry/receipt.json', receipt)
    return receipt


def create_builder():
    receipt = resolve_builder()
    # The isolated buildx directory makes an existing unrelated builder invisible.
    code, _ = command('builder-absent', ['docker', 'buildx', 'inspect', '--builder', BUILDER], allow_failure=True)
    if code == 0:
        raise ValueError('builder already exists; no takeover')
    command('builder-create', ['docker', 'buildx', 'create', '--name', BUILDER,
        '--driver', 'docker-container', '--driver-opt', 'image=' + receipt['image'],
        '--driver-opt', 'env.BUILDKIT_STEP_LOG_MAX_SIZE=50000000',
        '--driver-opt', 'env.BUILDKIT_STEP_LOG_MAX_SPEED=50000000', '--platform', 'linux/amd64'])
    command('builder-bootstrap', ['docker', 'buildx', 'inspect', '--builder', BUILDER, '--bootstrap'], timeout=300)
    # Buildx deterministically names its one node; inspect this exact name only.
    name = 'buildx_buildkit_' + BUILDER + '0'
    _, raw = command('builder-container-inspect', ['docker', 'container', 'inspect', name])
    container = json.loads(raw)[0]
    if container['Config']['Image'] != receipt['image'] or container['HostConfig']['PortBindings']:
        raise ValueError('builder image/ports mismatch')
    _, raw = command('builder-image-inspect', ['docker', 'image', 'inspect', container['Image']])
    image = json.loads(raw)[0]
    if image['Id'] != 'sha256:' + receipt['config_sha256'] or image['Architecture'] != 'amd64' or image['Os'] != 'linux':
        raise ValueError('loaded BuildKit config mismatch')
    mounts = container['Mounts']
    if len(mounts) != 1 or mounts[0]['Type'] != 'volume' or mounts[0]['Destination'] != '/var/lib/buildkit':
        raise ValueError('unexpected builder mounts')
    receipt.update(name=BUILDER, container_id=container['Id'], image_id=container['Image'], volume=mounts[0]['Name'])
    save(ART / 'builder.json', receipt)
    return receipt


def build(label, target, network, no_cache=False, extra=None):
    receipt = context()  # Caller manifests are never used as whitelist authority.
    if extra:
        raise ValueError('caller-supplied build arguments/cache/target selectors are forbidden')
    if target != 'acquisition-import':
        if target != 'cli-candidate' or network != 'none' or no_cache or extra:
            raise ValueError('native invocation differs from finite offline recipe/cache contract')
        native_gate(label + '-prebuild', receipt)
    else:
        if network != 'none' or no_cache or label != 'acquisition-import-probe':
            raise ValueError('unsupported frontend probe/network/cache/owned output')
        validate_acquisition('acquisition', label + '-prebuild', context(original=True))
        verify_builder(label + '-prebuild')
    save(ART / label / 'context.json', receipt)
    out = SCRATCH / label
    owned(out).mkdir(mode=0o700)
    argv = ['docker', 'buildx', 'build', '--builder', BUILDER, '--platform', 'linux/amd64',
            '--progress=plain', '--network=' + network, '--target', target, '--provenance=mode=max',
            '--output', 'type=oci,tar=false,dest=' + str(out / 'oci'),
            '--output', 'type=local,dest=' + str(out / 'rootfs'),
            '--metadata-file', str(out / 'metadata.json')]
    if no_cache:
        argv.append('--no-cache')
    elif target == 'cli-candidate':
        # Fresh native steps, preserving only the independently measured
        # acquisition-only offline cache. No caller cache/image selectors.
        argv.extend(['--no-cache-filter', 'native-build,cli-candidate'])
    argv.extend(['--build-context', FRONTEND_INPUT])
    argv.extend(['-f', str(FRONTEND_CONTEXT / 'Dockerfile'), str(FRONTEND_CONTEXT)])
    code, _ = command(label, argv, timeout=3600, allow_failure=True)
    return code


def blob(layout, descriptor):
    digest = descriptor['digest']
    if not re.fullmatch(r'sha256:[0-9a-f]{64}', digest):
        raise ValueError('unsupported OCI digest')
    raw = read(layout / 'blobs/sha256' / digest[7:], digest[7:])
    if len(raw) != descriptor['size']:
        raise ValueError('OCI size mismatch')
    return raw


def oci(layout):
    index_raw = read(layout / 'index.json')
    index = parse_json(index_raw)
    if index.get('schemaVersion') != 2 or len(index['manifests']) != 1:
        raise ValueError('OCI exporter wrapper cardinality')
    wrapper = index['manifests'][0]
    if wrapper['mediaType'] != 'application/vnd.oci.image.index.v1+json':
        raise ValueError('OCI exporter wrapper type')
    platform_index = parse_json(blob(layout, wrapper))
    if platform_index.get('schemaVersion') != 2:
        raise ValueError('OCI platform index version')
    descriptors = platform_index['manifests']
    images = [d for d in descriptors if d.get('platform', {}).get('architecture') != 'unknown'
              and d.get('annotations', {}).get('vnd.docker.reference.type') != 'attestation-manifest']
    if len(images) != 1:
        raise ValueError('ambiguous OCI output')
    desc = images[0]
    if desc.get('platform') != {'architecture': 'amd64', 'os': 'linux'}:
        raise ValueError('OCI image descriptor platform')
    manifest = parse_json(blob(layout, desc))
    config_raw = blob(layout, manifest['config'])
    config = parse_json(config_raw)
    if config['os'] != 'linux' or config['architecture'] != 'amd64':
        raise ValueError('OCI platform mismatch')
    # Verify attestation descriptors and their blobs too, never trusting metadata-file identity.
    attestations = [d for d in descriptors if d != desc]
    if len(descriptors) != 2 or len(attestations) != 1:
        raise ValueError('OCI attestation cardinality')
    attestation_desc = attestations[0]
    if (attestation_desc.get('platform') != {'architecture': 'unknown', 'os': 'unknown'} or
        attestation_desc.get('annotations') != {'vnd.docker.reference.type': 'attestation-manifest',
                                               'vnd.docker.reference.digest': desc['digest']}):
        raise ValueError('OCI attestation reference binding')
    attestation_manifest = parse_json(blob(layout, attestation_desc))
    blob(layout, attestation_manifest['config'])
    attestation_layers = attestation_manifest['layers']
    if len(attestation_layers) != 1 or attestation_layers[0]['mediaType'] != 'application/vnd.in-toto+json':
        raise ValueError('OCI provenance layer cardinality/type')
    attestation = parse_json(blob(layout, attestation_layers[0]))
    computed = []
    for layer in manifest['layers']:
        raw = blob(layout, layer)
        if layer['mediaType'] == 'application/vnd.oci.image.layer.v1.tar+gzip':
            with gzip.GzipFile(fileobj=io.BytesIO(raw)) as stream:
                digest = hashlib.sha256()
                for chunk in iter(lambda: stream.read(1024 * 1024), b''):
                    digest.update(chunk)
            computed.append('sha256:' + digest.hexdigest())
        elif layer['mediaType'] == 'application/vnd.oci.image.layer.v1.tar':
            computed.append('sha256:' + sha(raw))
        else:
            raise ValueError('unsupported native layer encoding')
    if config.get('rootfs') != {'type': 'layers', 'diff_ids': computed}:
        raise ValueError('computed OCI layer count/order/diff_ids mismatch')
    return {'oci_index_sha256': sha(index_raw), 'oci_manifest_sha256': desc['digest'][7:],
            'oci_config_sha256': sha(config_raw), 'image_id': 'sha256:' + sha(config_raw),
            'manifest': manifest, 'config': config, 'computed_diff_ids': computed,
            'wrapper_digest': wrapper['digest'], 'attestation_descriptor': attestation_desc,
            'attestation': attestation}


def frontend_source(binding):
    definition = binding['attestation']['predicate']['buildDefinition']
    operations = definition['internalParameters']['buildConfig']['llbDefinition']
    sources = [op for op in operations if 'source' in op['op']['Op']]
    if len(operations) != 2 or len(sources) != 1:
        raise ValueError('immutable frontend definition is not exactly source plus terminal output')
    op = sources[0]
    source = op['op']['Op']['source']
    expected_identifier = 'oci-layout://docker.io/library/acquisition-input@sha256:' + ACQUISITION_MANIFEST
    attrs = source.get('attrs', {})
    if (source.get('identifier') != expected_identifier or set(attrs) != {'oci.session', 'oci.store'} or
        any(not re.fullmatch('[a-z0-9]{20,40}', value) for value in attrs.values()) or
        op['op'].get('platform') != {'Architecture': 'amd64', 'OS': 'linux'}):
        raise ValueError('immutable frontend source/protocol/store/platform differs')
    named = 'oci-layout://' + attrs['oci.store'] + '@sha256:' + ACQUISITION_MANIFEST
    expected_args = {'context:acquisition-input': named, 'force-network-mode': 'none',
                     'frontend.caps': 'moby.buildkit.frontend.contexts+forward', 'target': 'acquisition-import'}
    if definition['externalParameters']['request']['args'] != expected_args:
        raise ValueError('immutable frontend context/network/target forwarding differs')
    material = {'uri': 'pkg:oci/acquisition-input?digest=sha256:' + ACQUISITION_MANIFEST + '&platform=linux%2Famd64',
                'digest': {'sha256': ACQUISITION_MANIFEST}}
    if definition['resolvedDependencies'] != [material]:
        raise ValueError('immutable frontend dependency does not bind exact acquisition manifest')
    return {'identifier': expected_identifier, 'named_context': named, 'store': attrs['oci.store'],
            'session': attrs['oci.session'], 'material': material, 'network': 'none'}


def local_provenance(raw, projected, binding, import_only=False):
    statement = parse_json(raw)
    attestation = binding['attestation']
    expected_type = {'_type': 'https://in-toto.io/Statement/v1',
                     'predicateType': 'https://slsa.dev/provenance/v1'}
    for obj in [statement, attestation]:
        if set(obj) != {'_type', 'predicateType', 'subject', 'predicate'}:
            raise ValueError('provenance statement shape')
        if any(obj.get(k) != v for k, v in expected_type.items()):
            raise ValueError('provenance statement protocol')
    if attestation['subject'] != []:
        raise ValueError('unexpected OCI statement image subjects')
    subjects = {}
    for item in statement['subject']:
        if set(item) != {'name', 'digest'} or set(item['digest']) != {'sha256'}:
            raise ValueError('local provenance subject shape')
        name, digest = item['name'], item['digest']['sha256']
        if (not name or name.startswith('/') or '..' in Path(name).parts or
            str(Path(name)) != name or name in subjects or not re.fullmatch('[0-9a-f]{64}', digest)):
            raise ValueError('local provenance subject path/duplicate/hash')
        subjects[name] = digest
    expected = {p: v['sha256'] for p, v in projected.items() if v['type'] == 'regular_file'}
    if subjects != expected:
        raise ValueError('local provenance subjects differ from exact image files')
    # Derive the single permitted exporter difference from the unique terminal
    # LLB output, and derive its value from the verified image's layer descriptors.
    predicate = attestation['predicate']
    definition = predicate['buildDefinition']['internalParameters']['buildConfig']['llbDefinition']
    roots = [op for op in definition if op['op'].get('Op') == {}]
    if len(roots) != 1 or len(roots[0].get('inputs', [])) != 1:
        raise ValueError('ambiguous terminal LLB output')
    output = roots[0]['inputs'][0]
    output_step, output_number = output.split(':')
    expected_output = 'step0:0' if import_only else 'step8:0'
    if output != expected_output or output_number != '0':
        raise ValueError('unreviewed acquisition output metadata step')
    steps = [op for op in definition if op['id'] == output_step]
    if import_only:
        frontend_source(binding)
    elif len(steps) != 1 or 'exec' not in steps[0]['op']['Op']:
        raise ValueError('terminal acquisition step is not the reviewed exec')
    layers = predicate['runDetails']['metadata']['buildkit_metadata']['layers']
    if layers.get(output) != [binding['manifest']['layers']]:
        raise ValueError('terminal exporter layer metadata differs from image layers')
    if import_only:
        if statement['predicate'] != predicate:
            raise ValueError('import-only local/OCI predicates must match exactly')
        difference = None
    else:
        local_layers = statement['predicate']['runDetails']['metadata']['buildkit_metadata']['layers']
        if output in local_layers:
            raise ValueError('local exporter unexpectedly declares terminal image layers')
        normalized = parse_json(json.dumps(predicate))
        del normalized['runDetails']['metadata']['buildkit_metadata']['layers'][output]
        if statement['predicate'] != normalized:
            raise ValueError('unexplained local/OCI provenance predicate difference')
        difference = '/runDetails/metadata/buildkit_metadata/layers/' + output
    return {'sha256': sha(raw), 'subject_count': len(subjects),
            'image_manifest_sha256': binding['oci_manifest_sha256'],
            'attestation_descriptor': binding['attestation_descriptor'],
            'derived_only_difference': difference,
            'import_only': import_only,
            'derived_terminal_layers': layers[output]}


def layer_inventory(layout, manifest):
    """Apply OCI layer path/whiteout semantics in memory; never extract untrusted paths."""
    files = {}
    for descriptor in manifest['layers']:
        raw = blob(layout, descriptor)
        with tarfile.open(fileobj=io.BytesIO(raw), mode='r:*') as archive:
            members = archive.getmembers()
            # Whiteouts apply to lower layers before the additions of this layer.
            for member in members:
                name = member.name.removeprefix('./').rstrip('/')
                if name in ['', '.']:
                    continue
                if name.startswith('/') or '..' in Path(name).parts:
                    raise ValueError('unsafe OCI member')
                parent, base = str(Path(name).parent), Path(name).name
                prefix = '' if parent == '.' else parent + '/'
                if base == '.wh..wh..opq':
                    files = {n: v for n, v in files.items() if not n.startswith(prefix)}
                elif base.startswith('.wh.'):
                    target = prefix + base[4:]
                    files = {n: v for n, v in files.items() if n != target and not n.startswith(target + '/')}
            for member in members:
                name = member.name.removeprefix('./').rstrip('/')
                if name in ['', '.'] or Path(name).name.startswith('.wh.'):
                    continue
                if member.isfile():
                    files[name] = {'type': 'regular_file', 'sha256': sha(archive.extractfile(member).read())}
                elif member.isdir():
                    files[name] = {'type': 'directory', 'sha256': None}
                elif member.issym():
                    files[name] = {'type': 'symlink', 'sha256': None, 'target': member.linkname}
                elif member.islnk():
                    target = member.linkname.removeprefix('./')
                    if target not in files or files[target]['type'] != 'regular_file':
                        raise ValueError('unresolved OCI hardlink')
                    files[name] = dict(files[target])
                else:
                    raise ValueError('unsupported OCI special member')
    return files


def root_inventory(rootfs):
    safe_directory(rootfs)
    files = {}
    def visit(directory):
        for path in sorted(directory.iterdir()):
            name = str(path.relative_to(rootfs))
            mode = path.lstat().st_mode
            if stat.S_ISDIR(mode):
                files[name] = {'type': 'directory', 'sha256': None}
                visit(path)
            elif stat.S_ISREG(mode):
                files[name] = {'type': 'regular_file', 'sha256': sha(read(path))}
            elif stat.S_ISLNK(mode):
                files[name] = {'type': 'symlink', 'sha256': None, 'target': os.readlink(path)}
            else:
                raise ValueError('unexpected rootfs file type')
    visit(rootfs)
    return files


def rooted_file(rootfs, name):
    """Resolve only image-local links, binding every path component; never host links."""
    safe_directory(rootfs)
    if name.startswith('/') or '..' in Path(name).parts:
        raise ValueError('unsafe image path')
    pending = list(Path(name).parts)
    resolved, chain, links = [], [], 0
    while pending:
        component = pending.pop(0)
        if component in ['', '.']:
            continue
        if component == '..':
            if not resolved:
                raise ValueError('image symlink escapes root')
            resolved.pop()
            continue
        relative = '/'.join([*resolved, component])
        path = rootfs / relative
        mode = path.lstat().st_mode
        if stat.S_ISLNK(mode):
            links += 1
            if links > 40:
                raise ValueError('image symlink cycle')
            target = os.readlink(path)
            chain.append({'path': relative, 'type': 'symlink', 'sha256': None, 'target': target})
            if target.startswith('/'):
                resolved = []
            pending = target.split('/') + pending
        elif stat.S_ISDIR(mode):
            chain.append({'path': relative, 'type': 'directory', 'sha256': None})
            resolved.append(component)
        elif stat.S_ISREG(mode) and not pending:
            raw = read(path)
            chain.append({'path': relative, 'type': 'regular_file', 'sha256': sha(raw)})
            return raw, chain
        else:
            raise ValueError('image keyring component type mismatch')
    raise ValueError('image path did not resolve to a regular file')


def verify_rootfs(label, evidence_label=None):
    evidence_label = evidence_label or label
    layout = SCRATCH / label / 'oci'
    binding = oci(layout)
    projected = layer_inventory(layout, binding['manifest'])
    actual = root_inventory(SCRATCH / label / 'rootfs')
    if 'provenance.json' in projected or actual.get('provenance.json', {}).get('type') != 'regular_file':
        raise ValueError('local exporter provenance is not exactly one separate regular file')
    provenance = local_provenance(read(SCRATCH / label / 'rootfs/provenance.json'), projected, binding,
                                  import_only=label == 'acquisition-import-probe')
    # Only a completely validated exporter statement is excluded from the image.
    del actual['provenance.json']
    extra = set(actual) - set(projected)
    missing = set(projected) - set(actual)
    different = [p for p in set(actual) & set(projected) if actual[p] != projected[p]]
    if extra or missing or different:
        save(ART / evidence_label / 'rootfs-oci-mismatch.json', {'extra': sorted(extra), 'missing': sorted(missing), 'different': sorted(different)})
        raise ValueError('exported rootfs does not match verified OCI layers')
    save(ART / evidence_label / 'rootfs-inventory.json', actual)
    save(ART / evidence_label / 'local-provenance-binding.json', provenance)
    save(ART / evidence_label / 'computed-layer-bindings.json', {'diff_ids': binding['computed_diff_ids'],
         'layer_count': len(binding['manifest']['layers']), 'oci_index_sha256': binding['oci_index_sha256'],
         'oci_manifest_sha256': binding['oci_manifest_sha256'], 'oci_config_sha256': binding['oci_config_sha256']})
    return binding, actual


def fetch_base():
    directory = ART / 'official-base'
    if directory.exists():
        raise ValueError('official base evidence exists; use verified retained bytes')
    manifest_raw = registry('library/php', 'sha256:' + BASE)
    manifest = parse_json(manifest_raw)
    config_raw = registry('library/php', manifest['config']['digest'], 'blobs')
    write(directory / 'manifest.json', manifest_raw)
    write(directory / 'config.json', config_raw)
    save(directory / 'acquisition.json', {'repository': 'library/php', 'manifest_sha256': BASE,
         'manifest_url': 'https://registry-1.docker.io/v2/library/php/manifests/sha256:' + BASE,
         'config_digest': manifest['config']['digest'], 'config_sha256': sha(config_raw),
         'transport': 'public Docker registry TLS; no publication/signature claim'})


def verify_base(label, acquisition, evidence_label):
    manifest_raw = read(ART / 'official-base/manifest.json', BASE)
    manifest = parse_json(manifest_raw)
    config_raw = read(ART / 'official-base/config.json', manifest['config']['digest'][7:])
    if len(config_raw) != manifest['config']['size']:
        raise ValueError('official base config size mismatch')
    config = parse_json(config_raw)
    if config.get('architecture') != 'amd64' or config.get('os') != 'linux':
        raise ValueError('official base platform mismatch')
    count = len(manifest['layers'])
    if len(config['rootfs']['diff_ids']) != count or acquisition['computed_diff_ids'][:count] != config['rootfs']['diff_ids']:
        raise ValueError('acquisition not based on pinned official rootfs')
    # Prove the signature-verification keyring is inherited unchanged from the
    # exact official base rather than furnished by the acquisition stage.
    base_manifest = dict(acquisition['manifest'], layers=acquisition['manifest']['layers'][:count])
    inherited = layer_inventory(SCRATCH / label / 'oci', base_manifest)
    keypath = 'usr/share/keyrings/debian-archive-keyring.gpg'
    current, keyring_chain = rooted_file(SCRATCH / label / 'rootfs', keypath)
    retained = read(SCRATCH / label / 'rootfs/usr/local/share/edufy-native-authority/debian-archive-keyring.gpg')
    if any(inherited.get(item['path']) != {k: v for k, v in item.items() if k != 'path'} for item in keyring_chain) or current != retained:
        raise ValueError('trusted base keyring mismatch')
    result = {'manifest_sha256': BASE, 'config_sha256': sha(config_raw),
              'inherited_diff_ids': config['rootfs']['diff_ids'], 'keyring_sha256': sha(current),
              'keyring_chain': keyring_chain,
              'inherited_layer_count': count, 'computed_acquisition_layer_count': len(acquisition['computed_diff_ids'])}
    save(ART / evidence_label / 'base-binding.json', result)
    return result


def release_hashes(raw):
    text = raw.decode()
    section = text.split('\nSHA256:\n', 1)[1]
    result = {}
    for line in section.splitlines():
        if not line.startswith(' '):
            break
        digest, size, name = line.split()
        if name in result or not re.fullmatch('[0-9a-f]{64}', digest):
            raise ValueError('Release checksum ambiguity')
        result[name] = (digest, int(size))
    return result


def package_entries(raw):
    result = {}
    for paragraph in raw.decode().split('\n\n'):
        fields = {}
        for line in paragraph.splitlines():
            if line and not line.startswith(' ') and ': ' in line:
                k, v = line.split(': ', 1)
                fields[k] = v
        if all(k in fields for k in ['Package', 'Version', 'Architecture', 'Filename', 'SHA256']):
            key = (fields['Package'], fields['Version'], fields['Architecture'])
            if key in result:
                raise ValueError('package index duplicate')
            result[key] = fields
    return result


def verified_package_index(release, index_raw):
    if (sha(index_raw), len(index_raw)) != release_hashes(release)['main/binary-amd64/Packages']:
        raise ValueError('signed package index mismatch')
    return package_entries(index_raw)


def checked_package(deb_raw, fields, entries, filename):
    if set(fields) != {'Package', 'Version', 'Architecture'}:
        raise ValueError('Debian package control fields differ')
    key = (fields['Package'], fields['Version'], fields['Architecture'])
    if key[2] not in ['amd64', 'all']:
        raise ValueError('unexpected Debian package architecture')
    item = entries[key]
    digest = sha(deb_raw)
    if digest != item['SHA256'] or len(deb_raw) != int(item['Size']):
        raise ValueError('downloaded deb differs from signed index')
    if not item['Filename'].startswith('pool/') or '..' in Path(item['Filename']).parts:
        raise ValueError('unsafe signed package filename')
    return {'name': key[0], 'version': key[1], 'architecture': key[2],
            'filename': item['Filename'], 'sha256': digest, 'local_filename': filename}


def verify_builder(evidence_label):
    receipt = parse_json(read(ACQUISITION_ART / 'builder.json', BUILDER_RECEIPT_SHA))
    expected = {'name': BUILDER, 'container_id': BUILDER_CONTAINER, 'volume': BUILDER_VOLUME,
                'image': 'moby/buildkit@sha256:' + BUILDKIT_MANIFEST,
                'image_id': 'sha256:' + BUILDKIT_CONFIG, 'config_sha256': BUILDKIT_CONFIG,
                'platform': 'linux/amd64'}
    if any(receipt.get(k) != v for k, v in expected.items()):
        raise ValueError('retained builder identity mismatch')
    # Check the isolated selected endpoint/options before contacting Buildx.
    # A forged instance file must not redirect inspection or a later build.
    node = parse_json(read(Path(ENV['BUILDX_CONFIG']) / 'instances' / BUILDER))
    if node.get('Name') != BUILDER or node.get('Driver') != 'docker-container' or len(node.get('Nodes', [])) != 1:
        raise ValueError('buildx selected a different builder')
    selected = node['Nodes'][0]
    options = {'image': expected['image'], 'env.BUILDKIT_STEP_LOG_MAX_SIZE': '50000000',
               'env.BUILDKIT_STEP_LOG_MAX_SPEED': '50000000'}
    if (selected.get('Name') != BUILDER + '0' or selected.get('Endpoint') != 'unix:///var/run/docker.sock' or
        selected.get('DriverOpts') != options or selected.get('Platforms') != [{'architecture': 'amd64', 'os': 'linux'}] or
        selected.get('Flags') != ['--allow-insecure-entitlement=network.host'] or selected.get('Files') is not None or
        node.get('Dynamic') is not False):
        raise ValueError('isolated buildx node/endpoint/options differ from exact owned builder')
    _, raw = command(evidence_label + '-builder-container', ['docker', 'container', 'inspect', BUILDER_CONTAINER])
    objects = parse_json(raw)
    if len(objects) != 1:
        raise ValueError('builder container cardinality')
    container = objects[0]
    mounts = container['Mounts']
    if (container['Id'] != BUILDER_CONTAINER or container['Image'] != expected['image_id'] or
        container['Config']['Image'] != expected['image'] or not container['State']['Running'] or
        container['HostConfig']['PortBindings'] or container['HostConfig']['Binds'] or
        len(mounts) != 1 or mounts[0]['Type'] != 'volume' or mounts[0]['Name'] != BUILDER_VOLUME or
        mounts[0]['Destination'] != '/var/lib/buildkit'):
        raise ValueError('actual owned builder container/state differs')
    _, raw = command(evidence_label + '-builder-image', ['docker', 'image', 'inspect', expected['image_id']])
    images = parse_json(raw)
    if (len(images) != 1 or images[0]['Id'] != expected['image_id'] or
        images[0]['Architecture'] != 'amd64' or images[0]['Os'] != 'linux'):
        raise ValueError('actual owned BuildKit config/platform differs')
    _, raw = command(evidence_label + '-builder-node', ['docker', 'buildx', 'inspect', '--builder', BUILDER])
    if not re.search(r'^Name:\s+' + re.escape(BUILDER) + r'\s*$', raw.decode(), re.MULTILINE):
        raise ValueError('buildx inspected a different builder')
    # Buildx inspect has no JSON format in the pinned local CLI. The verified
    # task-owned instance supplies node/options alongside the live name above.
    save(ART / evidence_label / 'owned-builder-binding.json', receipt)
    return receipt


def validate_acquisition(label, evidence_label, context_receipt=None):
    if label not in ['acquisition', 'offline-cache-probe', 'acquisition-import-probe']:
        raise ValueError('not an exact owned acquisition export')
    retained_raw = read(ACQUISITION_ART / 'acquisition/debian-lock.json', ACQUISITION_LOCK_SHA)
    retained = parse_json(retained_raw)
    receipt = context_receipt or context(original=True)
    original_context = parse_json(read(ACQUISITION_ART / 'acquisition/context.json', ACQUISITION_CONTEXT_SHA))
    if receipt != original_context:
        raise ValueError('current context differs from actually acquired context')
    binding, inventory = verify_rootfs(label, evidence_label)
    if (binding['oci_manifest_sha256'] != ACQUISITION_MANIFEST or
        binding['oci_config_sha256'] != ACQUISITION_CONFIG or
        (label == 'acquisition' and binding['oci_index_sha256'] != ACQUISITION_INDEX)):
        raise ValueError('actual acquisition OCI identity differs from verified acquisition')
    base = verify_base(label, binding, evidence_label)
    rootfs = SCRATCH / label / 'rootfs'
    evidence = rootfs / 'usr/local/share/edufy-native-authority'
    lists = evidence / 'apt-lists'
    releases = list(lists.glob('*_InRelease'))
    if len(releases) != 1:
        raise ValueError('signed Release cardinality')
    release = read(releases[0], INRELEASE)
    keyring = evidence / 'debian-archive-keyring.gpg'
    command(evidence_label + '-gpgv', ['gpgv', '--keyring', str(keyring), str(releases[0])])
    indexes = list(lists.glob('*_main_binary-amd64_Packages*'))
    if len(indexes) != 1:
        raise ValueError('Packages index cardinality')
    index = indexes[0]
    if index.suffix == '.lz4':
        _, index_raw = command(evidence_label + '-index-decompress', ['/usr/lib/apt/apt-helper', 'cat-file', str(index)])
    else:
        index_raw = read(index)
    entries = verified_package_index(release, index_raw)
    packages, validations = [], []
    expected_names = [p['local_filename'] for p in retained['packages']]
    actual_names = sorted(p.name for p in (rootfs / 'var/cache/apt/archives').glob('*.deb'))
    if not expected_names or actual_names != expected_names or len(set(expected_names)) != len(expected_names):
        raise ValueError('exact acquired deb file set differs from verified lock')
    for number, deb in enumerate(sorted((rootfs / 'var/cache/apt/archives').glob('*.deb'))):
        deb_raw = read(deb)  # regular-file/type and every parent checked
        _, raw = command(evidence_label + '-deb-' + str(number), ['dpkg-deb', '-f', str(deb), 'Package', 'Version', 'Architecture'])
        fields = dict(line.split(': ', 1) for line in raw.decode().splitlines())
        packages.append(checked_package(deb_raw, fields, entries, deb.name))
        validations.append(dict(packages[-1], type='regular_file', size=len(deb_raw)))
    if not packages:
        raise ValueError('empty Debian closure')
    lock = {'inrelease_sha256': INRELEASE, 'signature_verification': 'acquisition-gpgv',
            'keyring_sha256': sha(read(keyring)), 'packages_index_sha256': sha(index_raw),
            'packages': packages, 'oci_manifest_sha256': binding['oci_manifest_sha256'],
            'oci_config_sha256': binding['oci_config_sha256']}
    if lock != retained:
        raise ValueError('retained complete acquisition lock differs from signed/OCI derivation')
    for name, raw in [('Packages', index_raw), ('InRelease', release), ('debian-archive-keyring.gpg', read(keyring))]:
        if read(ACQUISITION_ART / 'acquisition' / name) != raw:
            raise ValueError('retained signed acquisition evidence differs from consumed rootfs')
    result = {'validated_lock': lock, 'debian_lock_sha256': sha(retained_raw),
              'package_validations': validations, 'base': base,
              'oci_index_sha256': binding['oci_index_sha256'],
              'oci_manifest_sha256': binding['oci_manifest_sha256'],
              'oci_config_sha256': binding['oci_config_sha256'],
              'wrapper_digest': binding['wrapper_digest'],
              'acquisition_exec_networks': {op['id']: op['op']['Op']['exec'].get('network', 0)
                  for op in binding['attestation']['predicate']['buildDefinition']['internalParameters']['buildConfig']['llbDefinition']
                  if 'exec' in op['op']['Op']},
              'context_inventory_sha256': receipt['inventory_sha256'],
              'rootfs_inventory_sha256': sha(json.dumps(inventory, sort_keys=True).encode())}
    if label == 'acquisition-import-probe':
        result['frontend_source'] = frontend_source(binding)
    save(ART / evidence_label / 'verified-acquisition.json', result)
    return result


def native_gate(evidence_label, receipt):
    # Always rederive the signed original before checking any consumption proof.
    acquired = validate_acquisition('acquisition', evidence_label + '-signed', context(original=True))
    builder = verify_builder(evidence_label)
    if receipt != context():
        raise ValueError('current immutable frontend context differs')
    probe = FRONTEND_PROBE
    if not probe.exists():
        raise ValueError('immutable acquisition frontend consumption unresolved; import-only probe required')
    # A caller flag/receipt is insufficient. Rederive the exact actual cached
    # export, signed packages, base, computed layers, context and manifest/config.
    consumed = validate_acquisition('acquisition-import-probe', evidence_label + '-consumed', context(original=True))
    metadata = parse_json(read(probe / 'metadata.json'))
    history, build_ref = verify_frontend_consumption(consumed, metadata, evidence_label)
    save(ART / evidence_label / 'immutable-frontend-binding.json', {'original': acquired, 'consumed': consumed,
         'builder': builder, 'build_ref': build_ref, 'live_history': history, 'native_network': 'none',
         'native_no_cache_filter': ['native-build', 'cli-candidate'],
         'build_context': FRONTEND_INPUT, 'consumer_context': receipt,
         'scope': 'exact verified immutable local acquisition OCI; fresh native stages'})


def verify_frontend_consumption(consumed, metadata, evidence_label):
    descriptor = metadata['containerimage.descriptor']
    if descriptor['digest'] != consumed['wrapper_digest']:
        raise ValueError('immutable frontend export metadata/OCI output differs')
    build_ref = metadata.get('buildx.build.ref', '')
    if not re.fullmatch(re.escape(BUILDER + '/' + BUILDER + '0/') + '[a-z0-9]{20,40}', build_ref):
        raise ValueError('immutable frontend came from another builder/node')
    if consumed['acquisition_exec_networks'] != {}:
        raise ValueError('import-only frontend contains RUN operations')
    _, raw = command(evidence_label + '-frontend-history', ['docker', 'buildx', 'history', 'inspect',
        '--builder', BUILDER, '--format', 'json', build_ref.split('/')[-1]])
    history = parse_json(raw)
    if (history.get('Ref') != build_ref.split('/')[-1] or history.get('Target') != 'acquisition-import' or
        history.get('Context') != str(FRONTEND_CONTEXT.relative_to(ROOT)) or history.get('Dockerfile') != 'Dockerfile' or
        history.get('Platform') != ['linux/amd64'] or history.get('Status') != 'completed' or history.get('Config') != {'Network': 'none'}):
        raise ValueError('actual immutable frontend build history differs')
    source = consumed['frontend_source']
    if history.get('NamedContexts') != [{'Name': 'acquisition-input', 'Value': source['named_context']}]:
        raise ValueError('actual immutable frontend history selected different named context')
    material = source['material']
    if history.get('Materials') != [{'URI': material['uri'], 'Digests': ['sha256:' + ACQUISITION_MANIFEST]}]:
        raise ValueError('actual immutable frontend history selected different material')
    for digest, kind in [(consumed['wrapper_digest'], 'application/vnd.oci.image.index.v1+json'),
                         ('sha256:' + ACQUISITION_MANIFEST, 'application/vnd.oci.image.manifest.v1+json')]:
        if sum(a.get('Digest') == digest and a.get('Type') == kind for a in history.get('Attachments', [])) != 1:
            raise ValueError('live frontend history does not bind imported OCI output')
    return history, build_ref


def verify_consumed_cache(consumed, metadata, evidence_label):
    descriptor = metadata['containerimage.descriptor']
    if descriptor['digest'] != consumed['wrapper_digest']:
        raise ValueError('offline cache export metadata/OCI output identity differs')
    build_ref = metadata.get('buildx.build.ref', '')
    if not re.fullmatch(re.escape(BUILDER + '/' + BUILDER + '0/') + '[a-z0-9]{20,40}', build_ref):
        raise ValueError('offline cache export came from another owned builder/node')
    if not consumed['acquisition_exec_networks'] or any(n != 2 for n in consumed['acquisition_exec_networks'].values()):
        raise ValueError('consumed acquisition has a networked RUN; not an offline cache proof')
    # The proof is joined to a live record returned by this exact owned BuildKit
    # instance, so a copied original export/self-rehashed caller receipt cannot
    # masquerade as the acquisition-only offline experiment.
    _, raw = command(evidence_label + '-cache-history', ['docker', 'buildx', 'history', 'inspect',
        '--builder', BUILDER, '--format', 'json', build_ref.split('/')[-1]])
    history = parse_json(raw)
    if (history.get('Ref') != build_ref.split('/')[-1] or history.get('Target') != 'acquisition' or
        history.get('Context') != str((SCRATCH / 'build-context').relative_to(ROOT)) or
        history.get('Dockerfile') != 'Dockerfile' or history.get('Platform') != ['linux/amd64'] or
        history.get('Status') != 'completed' or history.get('Config') != {}):
        raise ValueError('actual offline acquisition build history differs')
    attachments = history.get('Attachments', [])
    for digest, kind in [(consumed['wrapper_digest'], 'application/vnd.oci.image.index.v1+json'),
                         ('sha256:' + ACQUISITION_MANIFEST, 'application/vnd.oci.image.manifest.v1+json')]:
        if sum(a.get('Digest') == digest and a.get('Type') == kind for a in attachments) != 1:
            raise ValueError('live owned cache record does not bind actual consumed OCI output')
    return history, build_ref


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('operation', choices=['prepare', 'validate', 'verify-acquisition', 'frontend-probe'])
    parser.add_argument('--label', default='controls-positive', help='new immutable revalidation evidence label')
    args = parser.parse_args()
    try:
        if args.operation in ['prepare', 'validate']:
            save(ART / (args.operation + '.json'), context(args.operation == 'prepare'))
        elif args.operation == 'verify-acquisition':
            if not (ART / 'official-base').exists():
                fetch_base()
            verify_builder(args.label)
            validate_acquisition('acquisition', args.label)
        else:
            code = build('acquisition-import-probe', 'acquisition-import', 'none')
            save(ART / 'acquisition-import-probe/result.json', {'exit_code': code,
                'scope': 'actual immutable acquisition import only; no native compile'})
            if code:
                raise ValueError('immutable acquisition import failed')
            consumed = validate_acquisition('acquisition-import-probe', 'frontend-positive')
            history, ref = verify_frontend_consumption(consumed,
                parse_json(read(SCRATCH / 'acquisition-import-probe/metadata.json')), 'frontend-positive')
            save(ART / 'frontend-positive/live-history-binding.json', {'history': history, 'build_ref': ref})
    except (ValueError, OSError, KeyError) as error:
        parser.exit(2, f'rejected: {error}\n')


if __name__ == '__main__':
    main()

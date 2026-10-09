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
ART = PLAN / 'artifacts/A2/resume-native-acceptance'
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
IMPORT_CONTEXT = SCRATCH / 'frontend/build-context'
FRONTEND_CONTEXT = SCRATCH / 'native-system-lzf/build-context'
NATIVE_HELPER = ROOT / 'docker/php/build-extensions-native.sh'
NATIVE_HELPER_SHA = '645fb6c711a372e46002bc8a546fd75d4b13b7398262a0c58cd62de9502a4ccb'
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
    if not original:
        files['inputs/build-extensions.sh'] = read(NATIVE_HELPER, NATIVE_HELPER_SHA)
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
    if not original:
        receipt['consumed_native_helper_sha256'] = NATIVE_HELPER_SHA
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


def local_provenance(raw, projected, binding, import_only=False, native_output=False):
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
    expected_output = 'step20:0' if native_output else ('step0:0' if import_only else 'step8:0')
    if output != expected_output or output_number != '0':
        raise ValueError('unreviewed acquisition output metadata step')
    steps = [op for op in definition if op['id'] == output_step]
    if import_only:
        frontend_source(binding)
    elif native_output:
        if len(steps) != 1 or 'file' not in steps[0]['op']['Op']:
            raise ValueError('terminal native step is not reviewed WORKDIR file operation')
    elif len(steps) != 1 or 'exec' not in steps[0]['op']['Op']:
        raise ValueError('terminal acquisition step is not the reviewed exec')
    layers = predicate['runDetails']['metadata']['buildkit_metadata']['layers']
    if layers.get(output) != [binding['manifest']['layers']]:
        raise ValueError('terminal exporter layer metadata differs from image layers')
    if native_output:
        expected_keys = {'step0:0', *['step' + str(n) + ':0' for n in range(2, 21)]}
        if set(layers) != expected_keys or len(binding['manifest']['layers']) != 37:
            raise ValueError('native exporter layer steps/count differ from finite recipe')
        for number in range(2, 21):
            if layers['step' + str(number) + ':0'] != [binding['manifest']['layers'][:17 + number]]:
                raise ValueError('native exporter intermediate layers are not exact image prefixes')
        if layers['step0:0'] != [binding['manifest']['layers'][:18]]:
            raise ValueError('native imported acquisition prefix differs')
        local_layers = statement['predicate']['runDetails']['metadata']['buildkit_metadata']['layers']
        if set(local_layers) != {'step0:0', 'step2:0'}:
            raise ValueError('native local exporter layer steps differ')
        normalized = parse_json(json.dumps(predicate))
        for number in range(3, 21):
            del normalized['runDetails']['metadata']['buildkit_metadata']['layers']['step' + str(number) + ':0']
        if statement['predicate'] != normalized:
            raise ValueError('unexplained native local/OCI predicate difference')
        difference = ['/runDetails/metadata/buildkit_metadata/layers/step' + str(n) + ':0' for n in range(3, 21)]
    elif import_only:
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
                                  import_only=label == 'acquisition-import-probe', native_output=label.startswith('native-resume-'))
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
        history.get('Context') != str(IMPORT_CONTEXT.relative_to(ROOT)) or history.get('Dockerfile') != 'Dockerfile' or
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



# Output validators are separate from frozen compilation inputs.
PHP_ARCHIVE = '58910198d19e873048fe87cdfe16bc790025417ede3d1651bfa1c4b533d573f2'
REDIS_ARCHIVE = '0d5141f634bd1db6c1ddcda053d25ecf2c4fc1c395430d534fd3f8d51dd7f0b5'
DETAIL = PLAN / 'artifacts/A2/native-startup-authority-detail'
DETAIL_PACKAGE_SHA = '8bc6958b522206233b8498e22c824c953bb74298f7f5aa4fe999512cec973613'


def checksum_manifest(raw):
    result = {}
    for line in raw.decode().splitlines():
        match = re.fullmatch(r'([0-9a-f]{64})  (\./[^\x00]+)', line)
        if not match:
            raise ValueError('malformed checksum manifest')
        name = match[2][2:]
        if name.startswith('/') or '..' in Path(name).parts or name in result:
            raise ValueError('unsafe/duplicate checksum member')
        result[name] = match[1]
    return result


def verify_record_manifest(directory, filename):
    expected = checksum_manifest(read(directory / filename))
    actual = root_inventory(directory)
    regular = {k: v['sha256'] for k, v in actual.items() if v['type'] == 'regular_file' and k != filename}
    if any(v['type'] == 'symlink' for v in actual.values()) or regular != expected:
        raise ValueError('retained record manifest/type/exact file set differs')
    return actual


def archive_sources(raw, prefix):
    result, links = {}, {}
    with tarfile.open(fileobj=io.BytesIO(raw), mode='r:*') as archive:
        for member in archive.getmembers():
            if not member.name.startswith(prefix):
                continue
            name = member.name[len(prefix):].rstrip('/')
            if not name:
                continue
            if name.startswith('/') or '..' in Path(name).parts:
                raise ValueError('unsafe archive source')
            if member.isfile():
                if name in result:
                    raise ValueError('duplicate archive source')
                result[name] = sha(archive.extractfile(member).read())
            elif member.issym():
                links[name] = member.linkname
            elif not member.isdir():
                raise ValueError('unsupported source archive member')
    if not result:
        raise ValueError('empty archive source closure')
    return result, links


def module_output_join(rootfs, module, php_raw, redis_raw):
    directory = rootfs / 'usr/local/share/edufy-native-authority/modules' / module
    inventory = verify_record_manifest(directory, 'records.sha256')
    digest = REDIS_ARCHIVE if module == 'redis' else PHP_ARCHIVE
    prefix = 'redis-6.3.0/' if module == 'redis' else 'php-8.5.8/ext/' + module + '/'
    if (read(directory / 'module-name').decode().strip() != module or
        read(directory / 'source-archive.sha256').decode().strip() != digest or
        read(directory / 'source-archive-prefix').decode().strip() != prefix or
        read(directory / 'toolchain-base-digest').decode().strip() != 'sha256:' + BASE):
        raise ValueError('module input identity differs')
    source = checksum_manifest(read(directory / 'source-files.sha256'))
    archived, links = archive_sources(redis_raw if module == 'redis' else php_raw, prefix)
    recorded_links = {}
    for line in read(directory / 'source-symlinks.tsv').decode().splitlines():
        name, target = line.split('\t', 1)
        if not name.startswith('./') or name[2:] in recorded_links:
            raise ValueError('module symlink record differs')
        recorded_links[name[2:]] = target
    if source != archived or recorded_links != links or read(directory / 'source-special-files'):
        raise ValueError('module pre-phpize source differs from pinned archive')
    installed = read(directory / 'installed-output-path').decode().strip()
    if not re.fullmatch(r'/usr/local/lib/php/extensions/[^/]+/' + re.escape(module) + r'\.so', installed):
        raise ValueError('module installed path differs')
    output, chain = rooted_file(rootfs, installed[1:])
    if chain[-1]['path'] != installed[1:] or read(directory / 'output' / (module + '.so')) != output:
        raise ValueError('retained and installed module bytes differ')
    if read(directory / 'installed-output.sha256').decode() != sha(output) + '  ' + installed + '\n':
        raise ValueError('module output hash record differs')
    header_names = read(directory / 'feature-header-paths').decode().splitlines()
    if len(set(header_names)) != len(header_names) or any(not n.startswith('./') or '..' in Path(n).parts for n in header_names):
        raise ValueError('feature header path ambiguity')
    headers = {'generated/headers/' + n[2:] for n in header_names}
    actual_headers = {n for n, v in inventory.items() if n.startswith('generated/headers/') and v['type'] == 'regular_file'}
    if headers != actual_headers:
        raise ValueError('complete feature header set differs')
    for name in header_names:
        source_name = name[2:]
        if source_name in archived and sha(read(directory / 'generated/headers' / source_name)) != archived[source_name]:
            raise ValueError('retained original feature header differs from pinned source archive')
    if read(directory / 'generated/headers/config.h') != read(directory / 'generated/config.h'):
        raise ValueError('generated feature config header copies differ')
    for name in ['config.log', 'config.status', 'config.h', 'Makefile']:
        read(directory / 'generated' / name)
    alternatives = {}
    for line in read(directory / 'absent-alternatives.tsv').decode().splitlines():
        name, reason = line.split('\t', 1)
        if name in alternatives or reason != 'absent in this phpize configure flow':
            raise ValueError('configuration alternative explanation differs')
        alternatives[name] = reason
    for name in ['config.nice', 'config.cache']:
        if ((directory / 'generated' / name).exists()) == (name in alternatives):
            raise ValueError('configuration alternative unexplained')
    if set(alternatives) - {'config.nice', 'config.cache'}:
        raise ValueError('unknown configuration alternative')
    configure = ['./configure', '--enable-option-checking=fatal']
    configure += {'gd': ['--with-freetype', '--with-jpeg', '--with-webp', '--with-avif', '--with-xpm'],
        'pdo_mysql': ['--with-pdo-mysql=mysqlnd'], 'pdo_pgsql': ['--with-pdo-pgsql=/usr'],
        'pgsql': ['--with-pgsql=/usr']}.get(module, [])
    if module == 'redis':
        configure = ['./configure', '--enable-redis', '--enable-redis-session', '--enable-redis-json',
          '--disable-redis-igbinary', '--disable-redis-msgpack', '--enable-redis-lzf', '--with-liblzf',
          '--enable-redis-zstd', '--with-libzstd=/usr', '--enable-redis-lz4', '--with-liblz4=/usr']
    expected_commands = {'phpize': ['phpize'], 'configure': configure, 'make': ['make', '-j1', 'V=1'],
         'install': ['make', 'install', 'V=1'], 'enable': ['docker-php-ext-enable', module]}
    commands = []
    cwd = '/usr/src/redis' if module == 'redis' else '/usr/src/php/ext/' + module
    for label, argv in expected_commands.items():
        environment = read(directory / (label + '.environment')).decode()
        if (read(directory / (label + '.argv')).decode().splitlines() != argv or
            read(directory / (label + '.cwd')).decode().strip() != cwd or
            read(directory / (label + '.exit')) != b'0\n' or
            'SOURCE_DATE_EPOCH=1784073600\n' not in environment):
            raise ValueError('recorded module command/configuration/environment differs')
        commands.append({'label': label, 'argv': argv, 'cwd': cwd, 'exit_code': 0,
            'environment_sha256': sha(environment.encode()),
            'log_sha256': sha(read(directory / (label + '.stdout-stderr')))})
    return {'archive_sha256': digest, 'records_sha256': sha(read(directory / 'records.sha256')),
        'output_sha256': sha(output), 'installed_path': installed, 'source_file_count': len(source),
        'generated_file_count': sum(n.startswith('generated/') and v['type'] == 'regular_file' for n, v in inventory.items()),
        'header_count': len(headers), 'commands': commands,
        'generated_origin': 'phpize/configure/compile using inherited pinned PHP helpers, headers and Debian toolchain',
        'configuration_sha256': {n: sha(read(directory / 'generated' / n)) for n in ['config.log', 'config.status', 'config.h', 'Makefile']}}


def check_runtime_probe(probe, configuration, shared):
    if probe.get('php_version') != '8.5.8' or probe.get('sapi') != 'cli' or probe.get('loaded_ini') is not None:
        raise ValueError('unexpected PHP version/SAPI/primary INI')
    if probe.get('scanned_ini') != [f['path'] for f in configuration]:
        raise ValueError('observed ordered INI configuration differs')
    if sorted(probe.get('shared_modules', [])) != sorted(shared) or len(probe.get('shared_modules', [])) != 12:
        raise ValueError('actual twelve shared modules differ')
    gd = probe.get('gd', {})
    if any(gd.get(k) is not True for k in ['FreeType Support', 'GIF Read Support', 'GIF Create Support',
            'JPEG Support', 'PNG Support', 'WBMP Support', 'XPM Support', 'XBM Support', 'WebP Support', 'AVIF Support']):
        raise ValueError('GD feature regression')
    redis = probe.get('redis', {})
    if redis.get('version') != '6.3.0' or redis.get('serializers') != ['php', 'json'] or redis.get('compression') != ['lzf', 'zstd', 'lz4']:
        raise ValueError('Redis feature regression')
    summary_raw = read(DETAIL / 'local-provenance-summary.json', DETAIL_PACKAGE_SHA)
    summary = parse_json(summary_raw)
    if summary['package_count'] != 73:
        raise ValueError('historical package count differs')
    modules = {n.lower() for n in probe.get('modules', [])}
    compatibility = []
    for ext, packages in sorted(summary['required_extensions'].items()):
        if ext[4:].lower() not in modules or any(p['constraint'] != '*' for p in packages):
            raise ValueError('actual historical extension requirement is unsatisfied')
        compatibility.append({'extension': ext, 'requirements': packages, 'actual_version': probe.get('versions', {}).get(ext[4:])})
    return {'package_count': 73, 'historical_summary_sha256': sha(summary_raw),
        'lock_sha256': summary['lock_sha256'], 'required_extensions': compatibility,
        'providers': summary['providers'], 'actual_lock_closure': historical_package_closure(probe, summary),
        'scope': 'exact historical 73 locked packages PHP and native extension requirements; providers are recorded separately'}


def compare_native_bytes(first, second):
    keys = ['native_files', 'native_dependencies', 'configuration']
    differences = []
    for group in keys:
        left = {x['path']: (x['type'], x['sha256'], x.get('target')) for x in first[group]}
        right = {x['path']: (x['type'], x['sha256'], x.get('target')) for x in second[group]}
        for name in sorted(set(left) | set(right)):
            if left.get(name) != right.get(name):
                differences.append({'group': group, 'path': name, 'first': left.get(name), 'second': right.get(name)})
    for group in ['loader_configuration']:
        left = {x['path']:(x['type'],x['sha256'],x.get('target')) for x in first.get('evidence',{}).get(group,[])}
        right = {x['path']:(x['type'],x['sha256'],x.get('target')) for x in second.get('evidence',{}).get(group,[])}
        for name in sorted(set(left)|set(right)):
            if left.get(name) != right.get(name):
                differences.append({'group':group,'path':name,'first':left.get(name),'second':right.get(name)})
    return {'native_bytes_equal': not differences, 'differences': differences,
        'scope': 'actual executables/shared modules, recursive linked native files and selected INI bytes; OCI/log timestamp equality is not implied'}




def native_output_provenance(binding, context_receipt, metadata):
    if metadata['containerimage.descriptor']['digest'] != binding['wrapper_digest']:
        raise ValueError('native metadata output identity differs from actual OCI')
    definition = binding['attestation']['predicate']['buildDefinition']
    operations = definition['internalParameters']['buildConfig']['llbDefinition']
    if len(operations) != 22 or [op['id'] for op in operations] != ['step'+str(n) for n in range(22)]:
        raise ValueError('native LLB operation inventory differs from exact finite recipe')
    files = expected_files()
    copied_inputs = ['inputs/build-extensions.sh', *sorted(n for n in files if n.startswith('inputs/conf.d/'))]
    local = operations[1]['op']['Op']['source']
    expected_local = {'identifier':'local://context', 'attrs':{
        'local.excludepatterns':json.dumps([line.rstrip('/') for line in files['.dockerignore'].decode().splitlines()],separators=(',',':')),
        'local.followpaths':json.dumps(copied_inputs,separators=(',',':')), 'local.sharedkeyhint':'context'}}
    if local != expected_local:
        raise ValueError('native actual local source whitelist/copy followpaths differ')
    for number, name in zip([2,*range(4,20)], copied_inputs):
        destination = ('/usr/local/share/edufy-native-authority/build-extensions.sh' if number == 2 else
            '/usr/local/etc/php/conf.d/' + name.removeprefix('inputs/conf.d/'))
        action = {'Action':{'copy':{'allowEmptyWildcard':True,'allowWildcard':True,'createDestPath':True,
            'dest':destination,'dirCopyContents':True,'followSymlink':True,'mode':-1,'src':'/'+name,'timestamp':-1}},
            'input':0,'output':0,'secondaryInput':1}
        previous = 'step0:0' if number == 2 else 'step'+str(number-1)+':0'
        if operations[number]['inputs'] != [previous,'step1:0'] or operations[number]['op']['Op'] != {'file':{'actions':[action]}}:
            raise ValueError('native actual COPY operation differs from finite recipe')
    run = files['Dockerfile'].decode().split('RUN --network=none ',1)[1].split('\n\nFROM native-build',1)[0].replace('\\\n','').rstrip()
    executable = operations[3]['op']['Op']['exec']
    acquisition_config = parse_json(read(SCRATCH / 'acquisition/oci/blobs/sha256' / ACQUISITION_CONFIG, ACQUISITION_CONFIG))['config']
    if (operations[3]['inputs'] != ['step2:0'] or executable.get('mounts') != [{'dest':'/'}] or
        executable['meta']['args'] != ['/bin/sh','-c',run] or executable['meta']['cwd'] != acquisition_config['WorkingDir'] or
        executable['meta']['env'] != binding['config']['config']['Env'] or executable['meta']['user'] != 'root'):
        raise ValueError('native actual installation/compile command/environment/mounts differ')
    expected_mkdir = {'file':{'actions':[{'Action':{'mkdir':{'makeParents':True,'mode':493,
        'owner':{'user':{'User':{}}},'path':'/app','timestamp':-1}},'input':0,'output':0,'secondaryInput':-1}]}}
    if operations[20]['inputs'] != ['step19:0'] or operations[20]['op']['Op'] != expected_mkdir or operations[21]['inputs'] != ['step20:0']:
        raise ValueError('native terminal WORKDIR/output operation differs')
    sources = [op['op']['Op']['source'] for op in operations if 'source' in op['op']['Op']]
    immutable = [s for s in sources if s.get('identifier', '').startswith('oci-layout://')]
    expected = 'oci-layout://docker.io/library/acquisition-input@sha256:' + ACQUISITION_MANIFEST
    if len(immutable) != 1 or immutable[0].get('identifier') != expected:
        raise ValueError('native output did not consume exact immutable acquisition OCI')
    if any(not s.get('identifier', '').startswith(('oci-layout://', 'local://')) for s in sources):
        raise ValueError('native output used an additional remote source')
    execs = [op['op']['Op']['exec'] for op in operations if 'exec' in op['op']['Op']]
    if len(execs) != 1 or any(op.get('network', 0) != 2 for op in execs):
        raise ValueError('actual native RUN was not networknone')
    args = definition['externalParameters']['request']['args']
    if (args.get('force-network-mode') != 'none' or args.get('target') != 'cli-candidate' or
        args.get('no-cache') != 'native-build,cli-candidate'):
        raise ValueError('native frontend selected another network/target')
    attrs = immutable[0]['attrs']
    if set(attrs) != {'oci.session','oci.store'} or any(not re.fullmatch('[a-z0-9]{20,40}',v) for v in attrs.values()):
        raise ValueError('native immutable acquisition store/session differs')
    named = 'oci-layout://' + attrs['oci.store'] + '@sha256:' + ACQUISITION_MANIFEST
    if args.get('context:acquisition-input') != named:
        raise ValueError('native named context/store binding differs')
    materials = definition['resolvedDependencies']
    material = {'uri': 'pkg:oci/acquisition-input?digest=sha256:' + ACQUISITION_MANIFEST + '&platform=linux%2Famd64',
                'digest': {'sha256': ACQUISITION_MANIFEST}}
    if materials != [material]:
        raise ValueError('native resolved source materials differ')
    return {'named_context': named, 'material': material, 'native_exec_count': len(execs),
        'native_exec_networks': [op['network'] for op in execs],
        'context_inventory_sha256': context_receipt['inventory_sha256'],
        'build_ref': metadata['buildx.build.ref'], 'wrapper_digest': binding['wrapper_digest']}


def distro_native_closure(rootfs, inventory, paths, inherited):
    status_raw, _ = rooted_file(rootfs, 'var/lib/dpkg/status')
    packages = {}
    for paragraph in status_raw.decode().split('\n\n'):
        fields = dict(line.split(': ', 1) for line in paragraph.splitlines() if ': ' in line and not line.startswith(' '))
        if fields.get('Status') == 'install ok installed':
            packages[fields['Package']] = {'name': fields['Package'], 'version': fields['Version'], 'architecture': fields['Architecture']}
    recorded = {}
    evidence = rootfs / 'usr/local/share/edufy-native-authority'
    for line in read(evidence / 'dpkg-packages').decode().splitlines():
        name, version, architecture = line.split('\t')
        recorded[name] = {'name': name, 'version': version, 'architecture': architecture}
    if recorded != packages:
        raise ValueError('retained installed distro state differs from image dpkg status')
    owners = {}
    for list_path in sorted((rootfs / 'var/lib/dpkg/info').glob('*.list')):
        package = list_path.name[:-5].split(':')[0]
        if package not in packages:
            continue
        for line in read(list_path).decode().splitlines():
            owners.setdefault(line.lstrip('/'), []).append(package)
    lock = parse_json(read(ACQUISITION_ART / 'acquisition/debian-lock.json', ACQUISITION_LOCK_SHA))
    signed = {p['name']: p for p in lock['packages']}
    result = []
    for path in sorted(paths):
        names = owners.get(path, [])
        if not names:
            if inventory[path] != inherited.get(path):
                raise ValueError('native dependency has neither distro owner nor inherited-base byte binding: ' + path)
            result.append({'path': '/' + path, 'origin': 'immutable official PHP base', 'base_manifest_sha256': BASE})
            continue
        if len(names) != 1:
            raise ValueError('native dependency distro owner ambiguity')
        package = packages[names[0]]
        acquired = signed.get(names[0])
        if acquired and all(package[k] == acquired[k] for k in ['version', 'architecture']):
            result.append({'path': '/' + path, 'origin': 'signed acquired Debian package', 'package': package,
                'deb_sha256': acquired['sha256'], 'signed_filename': acquired['filename'], 'inrelease_sha256': INRELEASE})
        elif inventory[path] == inherited.get(path):
            result.append({'path': '/' + path, 'origin': 'inherited Debian package in immutable official PHP base',
                'package': package, 'base_manifest_sha256': BASE})
        else:
            raise ValueError('native dependency lacks signed-acquired or inherited bytes: ' + path)
    return {'status_sha256': sha(status_raw), 'installed_package_count': len(packages), 'files': result}


def recursive_elf_closure(rootfs, inventory, seed_paths, evidence_label):
    pending, visited, files, edges = list(seed_paths), set(), {}, []
    search = ['usr/local/lib', 'lib/x86_64-linux-gnu', 'usr/lib/x86_64-linux-gnu', 'lib64', 'lib', 'usr/lib']
    while pending:
        requested = pending.pop(0)
        raw, chain = rooted_file(rootfs, requested)
        actual = chain[-1]['path']
        for item in chain:
            if item['type'] != 'directory':
                files[item['path']] = dict(item, path='/' + item['path'], source_binding='recursive ELF resolution')
        if actual in visited:
            continue
        visited.add(actual)
        if not raw.startswith(b'\x7fELF'):
            raise ValueError('recursive native dependency is not ELF')
        _, text_raw = command(evidence_label + '-elf-' + str(len(visited)),
            ['readelf', '-W', '-h', '-l', '-d', str(rootfs / actual)])
        text = text_raw.decode()
        if 'Class:                             ELF64' not in text or 'Advanced Micro Devices X86-64' not in text:
            raise ValueError('native ELF class/machine differs')
        extra_search = []
        for value in re.findall(r'\((?:RUNPATH|RPATH)\).*?\[([^]]+)\]', text):
            for entry in value.split(':'):
                entry = entry.replace('${ORIGIN}', str(Path(actual).parent)).replace('$ORIGIN', str(Path(actual).parent))
                entry = entry.lstrip('/')
                if not entry or '$' in entry or '..' in Path(entry).parts:
                    raise ValueError('unsupported unsafe/relative ELF loader search path')
                extra_search.append(entry)
        dependencies = re.findall(r'\(NEEDED\).*?\[([^]]+)\]', text)
        interpreter = re.findall(r'Requesting program interpreter: ([^]]+)\]', text)
        if len(interpreter) > 1:
            raise ValueError('ELF interpreter ambiguity')
        for interp in interpreter:
            if not interp.startswith('/'):
                raise ValueError('relative ELF interpreter')
            pending.append(interp[1:]); edges.append({'from': '/' + actual, 'interpreter': interp})
        for name in dependencies:
            if '/' in name:
                raise ValueError('unexpected path-bearing DT_NEEDED')
            choices = []
            for directory in [*extra_search, *search]:
                candidate = directory + '/' + name
                try:
                    _, candidate_chain = rooted_file(rootfs, candidate)
                    choices.append((candidate, candidate_chain[-1]['path']))
                except FileNotFoundError:
                    continue
            if not choices or len({p[1] for p in choices}) != 1:
                raise ValueError('unresolved or ambiguous ELF dependency: ' + name)
            selected = choices[0][0]
            edges.append({'from': '/' + actual, 'needed': name, 'resolved': '/' + selected})
            pending.append(selected)
    return {'files': [files[n] for n in sorted(files)], 'edges': edges,
        'elf_file_count': len(visited), 'loader_scope': 'recorded RPATH/RUNPATH plus finite Debian amd64 standard paths; ambiguous resolutions rejected'}


def verify_native_output(label, run_art, evidence_label, probe=None):
    if not re.fullmatch(r'native-[a-z0-9-]+', label) or not re.fullmatch(r'[a-z0-9-]+', evidence_label):
        raise ValueError('unsafe native output label')
    rootfs = SCRATCH / label / 'rootfs'
    binding, inventory = verify_rootfs(label, evidence_label)
    metadata = parse_json(read(SCRATCH / label / 'metadata.json'))
    receipt = parse_json(read(run_art / label / 'context.json'))
    if receipt != context():
        raise ValueError('native consumed context differs from immutable compilation inputs')
    provenance = native_output_provenance(binding, receipt, metadata)
    live_history = native_live_history(run_art, label, binding, provenance, evidence_label)
    run = parse_json(read(run_art / 'commands' / label / 'command.json'))
    argv = run['argv']
    if (run['exit_code'] != 0 or '--network=none' not in argv or
        argv[argv.index('--target') + 1] != 'cli-candidate' or
        argv[argv.index('--no-cache-filter') + 1] != 'native-build,cli-candidate' or
        argv[argv.index('--build-context') + 1] != FRONTEND_INPUT or argv[-1] != str(FRONTEND_CONTEXT)):
        raise ValueError('native successful command/cache/context binding differs')
    for stream in ['stdout', 'stderr']:
        read(run_art / 'commands' / label / stream, run[stream + '_sha256'])
    evidence = rootfs / 'usr/local/share/edufy-native-authority'
    evidence_inventory = verify_record_manifest(evidence, 'build-evidence.sha256')
    if read(evidence / 'build-extensions.sh', NATIVE_HELPER_SHA) != expected_files()['inputs/build-extensions.sh']:
        raise ValueError('consumed retention helper differs')
    files = expected_files()
    php_raw = files['inputs/php-8.5.8.tar.xz']; redis_raw = files['inputs/redis-6.3.0.tgz']
    if sha(php_raw) != PHP_ARCHIVE or sha(redis_raw) != REDIS_ARCHIVE:
        raise ValueError('actual module archive pins differ')
    modules_dir = evidence / 'modules'
    if sorted(p.name for p in modules_dir.iterdir()) != sorted(MODULES):
        raise ValueError('eleven module evidence set differs')
    modules = {m: module_output_join(rootfs, m, php_raw, redis_raw) for m in MODULES}
    ini_prefix = 'usr/local/etc/php/conf.d/'
    ini_names = sorted(n for n in inventory if n.startswith(ini_prefix) and inventory[n]['type'] != 'directory')
    expected_ini = {ini_prefix + n.removeprefix('inputs/conf.d/'): sha(raw) for n, raw in files.items() if n.startswith('inputs/conf.d/')}
    if set(ini_names) != set(expected_ini) or any(inventory[n] != {'type': 'regular_file', 'sha256': expected_ini[n]} for n in ini_names):
        raise ValueError('sixteen configuration file bytes/types/set differs')
    if any(n in inventory for n in ['usr/local/etc/php/php.ini', 'app/artisan', 'inputs']):
        raise ValueError('unexpected primary INI/source/application')
    configuration = [dict(inventory[n], path='/' + n, source_binding='exact reviewed observed INI bytes') for n in ini_names]
    extension_paths = sorted(n for n in inventory if re.fullmatch(r'usr/local/lib/php/extensions/[^/]+/[^/]+\.so', n))
    shared = [Path(n).stem for n in extension_paths]
    if sorted(shared) != sorted([*MODULES, 'sodium']):
        raise ValueError('exact twelve shared module files differ')
    base_manifest = parse_json(read(run_art / 'official-base/manifest.json', BASE))
    inherited = layer_inventory(SCRATCH / label / 'oci', dict(binding['manifest'], layers=binding['manifest']['layers'][:len(base_manifest['layers'])]))
    for name in ['usr/local/bin/php', 'usr/local/sbin/php-fpm', *[n for n in extension_paths if n.endswith('/sodium.so')]]:
        if inventory[name] != inherited.get(name):
            raise ValueError('inherited executable/sodium bytes differ')
    toolchain_header_bindings = {}
    for path, item in evidence_inventory.items():
        prefix = 'toolchain/php-headers/'
        if path.startswith(prefix) and item['type'] == 'regular_file':
            inherited_name = 'usr/local/include/php/' + path.removeprefix(prefix)
            if inherited.get(inherited_name) != item:
                raise ValueError('retained pre-compilation PHP toolchain header differs from inherited immutable base')
            toolchain_header_bindings[inherited_name] = item['sha256']
    if not toolchain_header_bindings:
        raise ValueError('empty inherited PHP toolchain header closure')
    seeds = ['usr/local/bin/php', 'usr/local/sbin/php-fpm', *extension_paths]
    elf = recursive_elf_closure(rootfs, inventory, seeds, evidence_label)
    native_files = [dict(inventory[n], path='/' + n, source_binding=(
        'module source/config/output join ' + Path(n).stem if n in extension_paths and not n.endswith('/sodium.so') else 'immutable official PHP base')) for n in seeds]
    native_files.append(dict(inventory['usr/bin/composer'], path='/usr/bin/composer', source_binding='pinned Composer 2.10.2 input'))
    if inventory['usr/bin/composer']['sha256'] != sha(files['inputs/composer.phar']):
        raise ValueError('installed Composer bytes differ')
    dependency_paths = {f['path'][1:] for f in elf['files']} - set(seeds)
    distro = distro_native_closure(rootfs, inventory, dependency_paths, inherited)
    runtime_probes = None
    if probe is not None:
        observed, runtime_probes = verified_probe_features(label, binding['image_id'])
        if observed != probe:
            raise ValueError('caller probe differs from actual bound diagnostic stdout')
    loader_configuration = []
    for name in sorted(n for n in inventory if n in ['etc/ld.so.cache','etc/ld.so.conf'] or n.startswith('etc/ld.so.conf.d/') and inventory[n]['type'] != 'directory'):
        _, chain = rooted_file(rootfs, name)
        for item in chain:
            if item['type'] != 'directory' and not any(f['path'] == '/'+item['path'] for f in loader_configuration):
                loader_configuration.append(dict(item,path='/'+item['path'],source_binding='actual output loader configuration; complete immutable OCI plus recorded installed distro state'))
    if not {'/etc/ld.so.cache','/etc/ld.so.conf'} <= {f['path'] for f in loader_configuration}:
        raise ValueError('missing native loader cache/configuration')
    compatibility = check_runtime_probe(probe, configuration, shared) if probe is not None else None
    record = {'schema_version': 1, 'platform': 'linux/amd64',
        **{k: binding[k] for k in ['oci_index_sha256', 'oci_manifest_sha256', 'oci_config_sha256', 'image_id']},
        'recipe_sha256': sha(files['Dockerfile']), 'rootfs_inventory_sha256': sha(json.dumps(inventory, sort_keys=True).encode()),
        'build_inputs': [{'kind': kind, 'url': url, 'sha256': digest, 'revision': revision} for kind, url, digest, revision in [
          ('official-base', 'docker.io/library/php@sha256:' + BASE, BASE, 'a819a7d09d5597ce6ebfa58b32003e5e052bac37'),
          ('php-source', 'https://www.php.net/distributions/php-8.5.8.tar.xz', PHP_ARCHIVE, '26b97507444c4fbda072f57dda1820f7b7d5e467'),
          ('redis-source', 'https://pecl.php.net/get/redis-6.3.0.tgz', REDIS_ARCHIVE, 'df4fab2de7fc327c54c94a13af2b9542e4fbd720'),
          ('acquisition-oci', FRONTEND_INPUT, ACQUISITION_MANIFEST, None)]],
        'builder': parse_json(read(run_art / (label + '-prebuild') / 'owned-builder-binding.json')),
        'deb_packages': parse_json(read(ACQUISITION_ART / 'acquisition/debian-lock.json', ACQUISITION_LOCK_SHA))['packages'],
        'compiled_features': probe or {}, 'native_files': native_files,
        'native_dependencies': [f for f in elf['files'] if f['path'][1:] not in seeds],
        'configuration': configuration, 'source_free_check': receipt, 'commands': [run], 'modules': modules,
        'evidence': {'build_evidence_sha256': sha(read(evidence / 'build-evidence.sha256')),
            'debian_lock_sha256': ACQUISITION_LOCK_SHA, 'oci_binding': provenance, 'source_output_joins': modules,
            'live_native_history': live_history, 'loader_configuration': loader_configuration,
            'recursive_elf': elf, 'distro': distro, 'package_compatibility': compatibility,
            'inherited_toolchain_headers': toolchain_header_bindings,
            'retained_evidence_file_count': sum(v['type'] == 'regular_file' for v in evidence_inventory.values()),
            'runtime_probes': runtime_probes,
            'compile_input_context_sha256': receipt['inventory_sha256'],
            'output_validator_sha256': sha(read(Path(__file__))),
            'output_schema_sha256': sha(read(ROOT / 'scripts/hybrid/native-build-record.schema.json'))}}
    import jsonschema
    if probe is None:
        save(ART / evidence_label / 'host-output-pending-runtime-probes.json', record)
        return record
    jsonschema.Draft202012Validator(parse_json(read(ROOT / 'scripts/hybrid/native-build-record.schema.json'))).validate(record)
    save(ART / evidence_label / 'native-build-record.json', record)
    return record



REPEAT_BUILDER = 'edufy-native-authority-a2-20261009-repeat2-6b4a7d'
REPEAT_LABEL = 'native-resume-20261009-fresh-repeat2'


def fresh_repeat():
    """Root-authorized finite fresh builder; never alters the acquisition builder."""
    label = REPEAT_LABEL
    available = os.statvfs(SCRATCH).f_bavail * os.statvfs(SCRATCH).f_frsize
    if available < 3_500_000_000:
        raise ValueError('fresh native repeat needs 3.5GB free task filesystem space; preserve failed exports and perform only exact owned cleanup first')
    receipt = context()
    native_gate(label + '-inputgate', receipt)
    repeat_root = SCRATCH / 'repeat-owned-2'
    if repeat_root.exists() or (SCRATCH / label).exists():
        raise ValueError('fresh repeat paths already exist; preserve previous run')
    owned(repeat_root).mkdir(mode=0o700)
    original_env = dict(ENV)
    try:
        for key, directory in [('HOME', 'home'), ('DOCKER_CONFIG', 'docker-config'), ('BUILDX_CONFIG', 'buildx'), ('TMPDIR', 'tmp')]:
            path = repeat_root / directory; path.mkdir(mode=0o700)
            ENV[key] = str(path)
        save(Path(ENV['DOCKER_CONFIG']) / 'config.json', {'auths': {}})
        volume = 'buildx_buildkit_' + REPEAT_BUILDER + '0_state'
        code, raw = command(label + '-absence-volume', ['docker', 'volume', 'inspect', volume], allow_failure=True)
        if code != 1 or raw.strip() != b'[]':
            raise ValueError('fresh volume already exists or absence inspection failed')
        error = read(ART / 'commands' / (label + '-absence-volume') / 'stderr').decode()
        if 'no such volume' not in error.lower():
            raise ValueError('fresh volume absence is not established')
        argv = ['docker', 'buildx', 'create', '--name', REPEAT_BUILDER, '--driver', 'docker-container',
            '--driver-opt', 'image=moby/buildkit@sha256:' + BUILDKIT_MANIFEST,
            '--driver-opt', 'env.BUILDKIT_STEP_LOG_MAX_SIZE=50000000',
            '--driver-opt', 'env.BUILDKIT_STEP_LOG_MAX_SPEED=50000000',
            '--platform', 'linux/amd64', 'unix:///var/run/docker.sock']
        command(label + '-create-builder', argv)
        command(label + '-bootstrap-builder', ['docker', 'buildx', 'inspect', '--builder', REPEAT_BUILDER, '--bootstrap'], timeout=180)
        _, raw = command(label + '-container', ['docker', 'container', 'inspect', 'buildx_buildkit_' + REPEAT_BUILDER + '0'])
        containers = parse_json(raw)
        if len(containers) != 1:
            raise ValueError('fresh builder container cardinality')
        container = containers[0]
        if (not re.fullmatch('[0-9a-f]{64}', container['Id']) or container['Id'] == BUILDER_CONTAINER or
            container['Image'] != 'sha256:' + BUILDKIT_CONFIG or
            container['Config']['Image'] != 'moby/buildkit@sha256:' + BUILDKIT_MANIFEST or
            not container['State']['Running'] or container['HostConfig']['PortBindings'] or container['HostConfig']['Binds'] or
            len(container['Mounts']) != 1 or container['Mounts'][0]['Type'] != 'volume' or
            container['Mounts'][0]['Name'] != volume or container['Mounts'][0]['Destination'] != '/var/lib/buildkit'):
            raise ValueError('actual fresh builder/container/image/mount/state differs')
        _, raw = command(label + '-volume', ['docker', 'volume', 'inspect', volume])
        volumes = parse_json(raw)
        if len(volumes) != 1 or volumes[0]['Name'] != volume:
            raise ValueError('fresh exact volume identity differs')
        _, raw = command(label + '-image', ['docker', 'image', 'inspect', 'sha256:' + BUILDKIT_CONFIG])
        images = parse_json(raw)
        if len(images) != 1 or images[0]['Id'] != 'sha256:' + BUILDKIT_CONFIG or images[0]['Os'] != 'linux' or images[0]['Architecture'] != 'amd64':
            raise ValueError('fresh BuildKit image config/platform differs')
        node = parse_json(read(Path(ENV['BUILDX_CONFIG']) / 'instances' / REPEAT_BUILDER))
        options = {'image': 'moby/buildkit@sha256:' + BUILDKIT_MANIFEST,
            'env.BUILDKIT_STEP_LOG_MAX_SIZE': '50000000', 'env.BUILDKIT_STEP_LOG_MAX_SPEED': '50000000'}
        if (node['Name'] != REPEAT_BUILDER or node['Driver'] != 'docker-container' or len(node['Nodes']) != 1 or
            node['Nodes'][0]['Name'] != REPEAT_BUILDER + '0' or node['Nodes'][0]['Endpoint'] != 'unix:///var/run/docker.sock' or
            node['Nodes'][0]['DriverOpts'] != options or
            node['Nodes'][0]['Platforms'] != [{'architecture': 'amd64', 'os': 'linux'}]):
            raise ValueError('fresh isolated builder selected unexpected endpoint/options/platform')
        fresh = {'name': REPEAT_BUILDER, 'image': 'moby/buildkit@sha256:' + BUILDKIT_MANIFEST,
            'container_id': container['Id'], 'image_id': container['Image'], 'volume': volume,
            'config_sha256': BUILDKIT_CONFIG, 'platform': 'linux/amd64'}
        save(ART / (label + '-prebuild') / 'owned-builder-binding.json', fresh)
        save(ART / (label + '-prebuild') / 'fresh-state-binding.json', {'builder': fresh, 'volume': volumes[0],
            'volume_absence_command': label + '-absence-volume', 'isolated_instance_sha256': sha(read(Path(ENV['BUILDX_CONFIG']) / 'instances' / REPEAT_BUILDER)),
            'compile_context': context(), 'old_builder_preserved': BUILDER_CONTAINER,
            'fresh_no_cache_filter': ['native-build', 'cli-candidate']})
        if context() != receipt:
            raise ValueError('compilation input changed during fresh builder preparation')
        save(ART / label / 'context.json', receipt)
        out = SCRATCH / label; owned(out).mkdir(mode=0o700)
        argv = ['docker', 'buildx', 'build', '--builder', REPEAT_BUILDER, '--platform', 'linux/amd64',
            '--progress=plain', '--network=none', '--target', 'cli-candidate', '--provenance=mode=max',
            '--output', 'type=oci,tar=false,dest=' + str(out / 'oci'), '--output', 'type=local,dest=' + str(out / 'rootfs'),
            '--metadata-file', str(out / 'metadata.json'), '--no-cache-filter', 'native-build,cli-candidate',
            '--build-context', FRONTEND_INPUT, '-f', str(FRONTEND_CONTEXT / 'Dockerfile'), str(FRONTEND_CONTEXT)]
        code, _ = command(label, argv, timeout=3600, allow_failure=True)
        save(ART / label / 'result.json', {'exit_code': code, 'fresh_builder': fresh,
            'compile_input_context_sha256': receipt['inventory_sha256'],
            'scope': 'actual fresh owned build state; unchanged native inputs; no startup authority'})
        return code
    finally:
        ENV.clear(); ENV.update(original_env)



PROBE_PROGRAM = r'''$mods=get_loaded_extensions();$versions=[];foreach($mods as $m){$versions[$m]=phpversion($m);}$shared=[];foreach(glob(ini_get('extension_dir').'/*.so') as $p){$n=basename($p,'.so');if(extension_loaded($n)){$shared[]=$n;}}$serializers=[];foreach(['PHP'=>'php','JSON'=>'json','IGBINARY'=>'igbinary','MSGPACK'=>'msgpack'] as $c=>$n){if(defined('Redis::SERIALIZER_'.$c)){$serializers[]=$n;}}$compression=[];foreach(['LZF'=>'lzf','ZSTD'=>'zstd','LZ4'=>'lz4'] as $c=>$n){if(defined('Redis::COMPRESSION_'.$c)){$compression[]=$n;}}echo json_encode(['php_version'=>PHP_VERSION,'sapi'=>PHP_SAPI,'loaded_ini'=>php_ini_loaded_file()?:null,'scanned_ini'=>array_map('trim',explode(',',trim(php_ini_scanned_files()))),'modules'=>$mods,'versions'=>$versions,'shared_modules'=>$shared,'gd'=>gd_info(),'redis'=>['version'=>phpversion('redis'),'serializers'=>$serializers,'compression'=>$compression]],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT),"\n";'''


def make_probe_archive(label):
    binding = oci(SCRATCH / label / 'oci')
    directory = SCRATCH / (label + '-probe-owned')
    if directory.exists():
        raise ValueError('probe owned directory exists; preserve previous execution')
    owned(directory).mkdir(mode=0o700)
    archive_path = directory / 'image.docker.tar.gz'
    config_name = binding['oci_config_sha256'] + '.json'
    manifest = [{'Config': config_name, 'RepoTags': [], 'Layers': [d[7:] + '/layer.tar' for d in binding['computed_diff_ids']]}]
    with tarfile.open(archive_path, 'w:gz') as archive:
        def add(name, raw):
            info = tarfile.TarInfo(name); info.size = len(raw); info.mode = 0o600; info.mtime = 1784073600
            archive.addfile(info, io.BytesIO(raw))
        add(config_name, blob(SCRATCH / label / 'oci', binding['manifest']['config']))
        add('manifest.json', json.dumps(manifest, separators=(',', ':')).encode())
        for descriptor, diff_id in zip(binding['manifest']['layers'], binding['computed_diff_ids']):
            raw = blob(SCRATCH / label / 'oci', descriptor)
            if descriptor['mediaType'].endswith('+gzip'):
                raw = gzip.decompress(raw)
            if sha(raw) != diff_id[7:]:
                raise ValueError('Docker archive uncompressed layer differs from actual OCI diff_id')
            add(diff_id[7:] + '/layer.tar', raw)
    save(ART / (label + '-probe') / 'import-binding.json', {'archive_path': str(archive_path),
        'archive_sha256': sha(read(archive_path)), 'config_sha256': binding['oci_config_sha256'],
        'manifest_sha256': binding['oci_manifest_sha256'], 'diff_ids': binding['computed_diff_ids'],
        'scope': 'Docker load archive reconstructed only from verified OCI config/layer bytes'})
    return archive_path, binding


def native_probes(label):
    if label not in ['native-resume-20261009-attempt3', REPEAT_LABEL]:
        raise ValueError('not an exact owned compiled output probe')
    archive, binding = make_probe_archive(label)
    image_id = binding['image_id']
    prefix = label + '-probe'
    command(prefix + '-load', ['docker', 'image', 'load', '--input', str(archive)], timeout=180)
    _, raw = command(prefix + '-image', ['docker', 'image', 'inspect', image_id])
    images = parse_json(raw)
    if (len(images) != 1 or images[0]['Id'] != image_id or images[0]['Architecture'] != 'amd64' or images[0]['Os'] != 'linux' or
        images[0]['RootFS']['Layers'] != binding['computed_diff_ids'] or images[0]['Config'].get('Volumes')):
        raise ValueError('loaded native image/config/layers/default volumes differ from OCI')
    # Read only the already reviewed observed environment, never any .env file.
    environment_raw = read(ROOT / 'architecture/authority/php-cli-startup-v1.json')
    environment = parse_json(environment_raw)['environment']
    if any(k in environment for k in ['PHPRC', 'PHP_INI_SCAN_DIR', 'LD_PRELOAD', 'LD_LIBRARY_PATH']):
        raise ValueError('startup-sensitive declared environment requires separate review')
    observations = []
    for operation, args in [('version', ['-v']), ('modules', ['-m']), ('ini', ['--ini']), ('info', ['-i']), ('features', ['-r', PROBE_PROGRAM])]:
        name = 'edufy-a2-' + label.removeprefix('native-') + '-' + operation
        argv = ['docker', 'container', 'create', '--name', name, '--network', 'none', '--read-only',
            '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--pids-limit', '32',
            '--entrypoint', '/usr/local/bin/php', '--workdir', '/app']
        for key, value in sorted(environment.items()):
            argv += ['--env', key + '=' + value]
        argv += [image_id, *args]
        _, raw = command(prefix + '-' + operation + '-create', argv)
        container_id = raw.decode().strip()
        if not re.fullmatch('[0-9a-f]{64}', container_id):
            raise ValueError('probe create did not return exact container ID')
        _, raw = command(prefix + '-' + operation + '-before', ['docker', 'container', 'inspect', container_id])
        containers = parse_json(raw)
        if len(containers) != 1:
            raise ValueError('probe container cardinality')
        c = containers[0]; host = c['HostConfig']
        if (c['Id'] != container_id or c['Image'] != image_id or c['Mounts'] or host['Binds'] or host['PortBindings'] or
            host['NetworkMode'] != 'none' or not host['ReadonlyRootfs'] or c['Path'] != '/usr/local/bin/php' or c['Args'] != args or
            host['CapDrop'] != ['ALL'] or 'no-new-privileges' not in host['SecurityOpt'] or c['Config']['WorkingDir'] != '/app'):
            raise ValueError('probe container image/argv/no-owner/no-DB/no-network/no-ports/read-only constraints differ')
        effective = dict(x.split('=', 1) for x in c['Config']['Env'])
        if any(effective.get(k) != v for k, v in environment.items()) or any(k in effective for k in ['PHPRC','PHP_INI_SCAN_DIR','LD_PRELOAD','LD_LIBRARY_PATH']):
            raise ValueError('probe effective declared environment differs')
        _, stdout = command(prefix + '-' + operation + '-start', ['docker', 'container', 'start', '--attach', container_id])
        _, raw = command(prefix + '-' + operation + '-after', ['docker', 'container', 'inspect', container_id])
        after = parse_json(raw)[0]
        if after['Id'] != container_id or after['Image'] != image_id or after['State']['Running'] or after['State']['ExitCode'] != 0:
            raise ValueError('actual bounded sourcefree PHP inspection failed')
        observations.append({'operation': operation, 'container_id': container_id, 'image_id': image_id,
            'argv': args, 'effective_environment': effective, 'stdout_sha256': sha(stdout), 'exit_code': after['State']['ExitCode']})
        if operation == 'features':
            probe = parse_json(stdout)
    save(ART / prefix / 'runtime-probes.json', {'image_id': image_id,
        'declared_environment_source_sha256': sha(environment_raw), 'observations': observations,
        'features': probe, 'scope': 'fixed PHP native diagnostic only; no application scripts/mounts/DB/ports/network; readonly container'})
    return probe




def retained_command(art, label, argv=None):
    record = parse_json(read(art / 'commands' / label / 'command.json'))
    if record['exit_code'] != 0 or (argv is not None and record['argv'] != argv):
        raise ValueError('retained command actual exit/argv differs')
    stdout = read(art / 'commands' / label / 'stdout', record['stdout_sha256'])
    stderr = read(art / 'commands' / label / 'stderr', record['stderr_sha256'])
    return record, stdout, stderr


def verified_probe_features(label, image_id):
    prefix = label + '-probe'
    proof = parse_json(read(ART / prefix / 'runtime-probes.json'))
    if proof['image_id'] != image_id or [x['operation'] for x in proof['observations']] != ['version','modules','ini','info','features']:
        raise ValueError('runtime probes do not bind exact native image and finite diagnostics')
    _, raw, _ = retained_command(ART, prefix + '-image', ['docker','image','inspect',image_id])
    images = parse_json(raw)
    if len(images) != 1 or images[0]['Id'] != image_id:
        raise ValueError('retained probe actual image differs')
    program_args = {'version':['-v'], 'modules':['-m'], 'ini':['--ini'], 'info':['-i'], 'features':['-r',PROBE_PROGRAM]}
    for observation in proof['observations']:
        operation = observation['operation']; container_id = observation['container_id']; expected = program_args[operation]
        if not re.fullmatch('[0-9a-f]{64}', container_id) or observation['image_id'] != image_id or observation['argv'] != expected:
            raise ValueError('runtime probe exact container/image/diagnostic differs')
        create, created, _ = retained_command(ART, prefix + '-' + operation + '-create')
        if (created.decode().strip() != container_id or create['argv'][-(len(expected)+1):] != [image_id,*expected] or
            create['argv'][:3] != ['docker','container','create']):
            raise ValueError('runtime probe actual creation identity differs')
        _, raw, _ = retained_command(ART, prefix + '-' + operation + '-before', ['docker','container','inspect',container_id])
        before = parse_json(raw)
        if len(before) != 1:
            raise ValueError('retained probe before container cardinality')
        c = before[0]; host = c['HostConfig']
        if (c['Id'] != container_id or c['Image'] != image_id or c['Mounts'] or host['Binds'] or host['PortBindings'] or
            host['NetworkMode'] != 'none' or not host['ReadonlyRootfs'] or c['Path'] != '/usr/local/bin/php' or
            c['Args'] != expected or host['CapDrop'] != ['ALL'] or 'no-new-privileges' not in host['SecurityOpt']):
            raise ValueError('retained actual sourcefree probe constraints differ')
        effective = dict(x.split('=',1) for x in c['Config']['Env'])
        if effective != observation['effective_environment'] or any(k in effective for k in ['PHPRC','PHP_INI_SCAN_DIR','LD_PRELOAD','LD_LIBRARY_PATH']):
            raise ValueError('retained probe effective environment differs')
        _, stdout, _ = retained_command(ART, prefix + '-' + operation + '-start', ['docker','container','start','--attach',container_id])
        if sha(stdout) != observation['stdout_sha256']:
            raise ValueError('actual diagnostic output differs')
        _, raw, _ = retained_command(ART, prefix + '-' + operation + '-after', ['docker','container','inspect',container_id])
        after = parse_json(raw)
        if len(after) != 1 or after[0]['Id'] != container_id or after[0]['Image'] != image_id or after[0]['State']['Running'] or after[0]['State']['ExitCode'] != 0:
            raise ValueError('actual diagnostic terminal state differs')
        if operation == 'features':
            features = parse_json(stdout)
        elif operation == 'info':
            info = stdout.decode()
    if features != proof['features']:
        raise ValueError('observed feature JSON differs from command stdout')
    for expected in ['Redis Support => enabled','Redis Version => 6.3.0','Available serializers => php, json',
                     'Available compression => lzf, zstd, lz4']:
        if expected not in info:
            raise ValueError('actual phpinfo feature mismatch: ' + expected)
    return features, {'path': str(ART / prefix / 'runtime-probes.json'),
        'sha256': sha(read(ART / prefix / 'runtime-probes.json')),
        'container_ids': [x['container_id'] for x in proof['observations']], 'image_id': image_id,
        'scope': 'actual sourcefree readonly no-network/no-ports/no-mount PHP diagnostic outputs and terminal inspections'}


def finalize_native_record(host_record_path, label, evidence_label):
    # The prior host record identifies the observed image, but cannot authorize
    # any output byte: rederive the complete rootfs/OCI/modules/distro closure.
    record = parse_json(read(host_record_path))
    probe, _ = verified_probe_features(label, record['image_id'])
    return verify_native_output(label, PLAN / 'artifacts/A2/resume-native', evidence_label, probe)





def historical_php_constraint(version, constraint):
    actual = tuple(int(x) for x in version.split('.'))
    for alternative in re.split(r'\s*\|+\s*', constraint):
        match = re.fullmatch(r'\^(\d+)\.(\d+)(?:\.(\d+))?', alternative)
        if match:
            lower = tuple(int(x or 0) for x in match.groups())
            if lower[0] != 0 and lower <= actual < (lower[0]+1, 0, 0):
                return True
            continue
        match = re.fullmatch(r'>=(\d+)\.(\d+)(?:\.(\d+))?', alternative)
        if match:
            if actual >= tuple(int(x or 0) for x in match.groups()):
                return True
            continue
        match = re.fullmatch(r'(\d+)\.(\d+) - (\d+)\.(\d+)', alternative)
        if match:
            lo_major, lo_minor, hi_major, hi_minor = map(int, match.groups())
            if (lo_major,lo_minor,0) <= actual < (hi_major,hi_minor+1,0):
                return True
            continue
        raise ValueError('unsupported historical PHP platform constraint: ' + constraint)
    return False


def historical_package_closure(probe, summary):
    path = ROOT / summary['historical_tree'] / 'composer.lock'
    raw = read(path, summary['lock_sha256'])
    lock = parse_json(raw)
    packages = lock['packages']
    if len(packages) != 73 or len({p['name'] for p in packages}) != 73:
        raise ValueError('actual historical locked package set differs')
    modules = {n.lower() for n in probe['modules']}
    results = []
    for package in [{'name':'root-platform','version':None,'require':lock['platform']},*packages]:
        requirements = {k:v for k,v in package.get('require',{}).items() if k == 'php' or k.startswith(('ext-','lib-','php-'))}
        for name, constraint in requirements.items():
            if name == 'php':
                if not historical_php_constraint(probe['php_version'], constraint):
                    raise ValueError('actual PHP version fails locked requirement')
            elif name.startswith('ext-'):
                if constraint != '*' or name[4:].lower() not in modules:
                    raise ValueError('actual loaded extension fails locked requirement')
            else:
                raise ValueError('unreviewed locked native platform requirement')
        results.append({'package':package['name'],'version':package['version'],'platform_requirements':requirements})
    return {'lock_sha256':sha(raw),'root_platform':results[0],'locked_packages':results[1:]}




def native_live_history(run_art, label, binding, provenance, evidence_label):
    builder = parse_json(read(run_art / (label+'-prebuild') / 'owned-builder-binding.json'))
    name = builder['name']
    if name not in [BUILDER, REPEAT_BUILDER]:
        raise ValueError('native history came from an unowned builder')
    expected_prefix = name+'/'+name+'0/'
    ref = provenance['build_ref']
    if not ref.startswith(expected_prefix) or not re.fullmatch('[a-z0-9]{20,40}',ref[len(expected_prefix):]):
        raise ValueError('native output build_ref differs from exact owned builder/node')
    original = dict(ENV)
    try:
        if name == REPEAT_BUILDER:
            for key,directory in [('DOCKER_CONFIG','docker-config'),('BUILDX_CONFIG','buildx')]:
                ENV[key] = str(SCRATCH/'repeat-owned-2'/directory)
        _,raw = command(evidence_label+'-native-history',['docker','buildx','history','inspect','--builder',name,'--format','json',ref[len(expected_prefix):]])
    finally:
        ENV.clear();ENV.update(original)
    history = parse_json(raw)
    expected = {'Ref':ref[len(expected_prefix):],'Target':'cli-candidate','Context':str(FRONTEND_CONTEXT.relative_to(ROOT)),
        'Dockerfile':'Dockerfile','Platform':['linux/amd64'],'Status':'completed','Config':{'Network':'none'},
        'NamedContexts':[{'Name':'acquisition-input','Value':provenance['named_context']}],
        'Materials':[{'URI':provenance['material']['uri'],'Digests':['sha256:'+ACQUISITION_MANIFEST]}]}
    if any(history.get(k)!=v for k,v in expected.items()):
        raise ValueError('actual completed native history/context/network/material differs')
    for digest,kind in [(binding['wrapper_digest'],'application/vnd.oci.image.index.v1+json'),
          ('sha256:'+binding['oci_manifest_sha256'],'application/vnd.oci.image.manifest.v1+json')]:
        if sum(a.get('Digest')==digest and a.get('Type')==kind for a in history.get('Attachments',[]))!=1:
            raise ValueError('actual native history does not attach exact output OCI')
    return {'build_ref':ref,'builder':builder,'history':history}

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

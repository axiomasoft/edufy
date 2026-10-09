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
ART = PLAN / 'artifacts/A2/native-sourcefree-build-implementation'
SCRATCH = ROOT / 'storage/hybrid/native-sourcefree-build-20261009-6b4a7d'
BUILDER = 'edufy-native-authority-a2-20261009-6b4a7d'
REVIEWED = PLAN / 'artifacts/A2/native-startup-authority-whitelist-correction'
PINS = {'prepare-context.py': '284583db32a2fc696f77ece53f71f04b0e26428994918a8486b906aa7ab2fcde',
        'Dockerfile.proposed': '96d3d2f91a6dea255be5c742100745a485abf2d6015e22d311c67fca65ff23c0',
        'build-extensions.sh': '5d86b2320ae1244d802496f45a9f2c7f68a880085f2b46575da9487b7a134cce'}
INRELEASE = '98b25b5cd185c59d34aa6e4c3e9b5b8f01bbe9d104fe2dcfbcd30dc0a14a59ed'
BASE = '7004a596b6f59aca4b385ef8b3727964a7275f2482725f292ef47a57ed0c6c82'
MODULES = 'bcmath exif gd intl pcntl pdo_mysql pdo_pgsql pgsql sockets zip redis'.split()
RECIPE = ROOT / 'docker/php/Dockerfile.cli-authority'
ENV = {'PATH': '/usr/bin:/bin', 'HOME': str(SCRATCH / 'home'),
       'DOCKER_CONFIG': str(SCRATCH / 'docker-config'), 'BUILDX_CONFIG': str(SCRATCH / 'buildx'),
       'TMPDIR': str(SCRATCH / 'tmp'), 'LC_ALL': 'C', 'BUILDX_METADATA_PROVENANCE': 'max'}


def sha(raw):
    return hashlib.sha256(raw).hexdigest()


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


def expected_files():
    files = preparer().expected_files()
    files['Dockerfile'] = read(RECIPE)
    # Recreate the reviewed exact-file whitelist, including descendant denials.
    patterns = ['**', '!inputs/', 'inputs/**', '!inputs/conf.d/', 'inputs/conf.d/**']
    for name in ['.dockerignore', *sorted(n for n in files if n != '.dockerignore')]:
        patterns.extend(('!' + name, name + '/**'))
    files['.dockerignore'] = ('\n'.join(patterns) + '\n').encode()
    return files


def context(prepare=False):
    init()
    module = preparer()
    files = expected_files()
    if prepare and not module.CONTEXT.exists():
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
    index = json.loads(index_raw)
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
    argv.extend(extra or [])
    argv.extend(['-f', str(SCRATCH / 'build-context/Dockerfile'), str(SCRATCH / 'build-context')])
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
    index = json.loads(index_raw)
    # Buildx wraps its platform index in the exporter index.
    descriptors = index['manifests']
    while len(descriptors) == 1 and 'index' in descriptors[0]['mediaType']:
        descriptors = json.loads(blob(layout, descriptors[0]))['manifests']
    images = [d for d in descriptors if d.get('platform', {}).get('architecture') != 'unknown'
              and d.get('annotations', {}).get('vnd.docker.reference.type') != 'attestation-manifest']
    if len(images) != 1:
        raise ValueError('ambiguous OCI output')
    desc = images[0]
    manifest = json.loads(blob(layout, desc))
    config_raw = blob(layout, manifest['config'])
    config = json.loads(config_raw)
    if config['os'] != 'linux' or config['architecture'] != 'amd64':
        raise ValueError('OCI platform mismatch')
    # Verify attestation descriptors and their blobs too, never trusting metadata-file identity.
    for item in descriptors:
        obj = json.loads(blob(layout, item))
        for layer in obj.get('layers', []):
            blob(layout, layer)
    for layer in manifest['layers']:
        blob(layout, layer)
    return {'oci_index_sha256': sha(index_raw), 'oci_manifest_sha256': desc['digest'][7:],
            'oci_config_sha256': sha(config_raw), 'image_id': 'sha256:' + sha(config_raw),
            'manifest': manifest, 'config': config}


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


def verify_rootfs(label):
    layout = SCRATCH / label / 'oci'
    binding = oci(layout)
    projected = layer_inventory(layout, binding['manifest'])
    actual = root_inventory(SCRATCH / label / 'rootfs')
    # The local exporter excludes buildx attestations from the filesystem; index
    # files created alongside a multi-platform local export are not image files.
    extra = set(actual) - set(projected)
    missing = set(projected) - set(actual)
    different = [p for p in set(actual) & set(projected) if actual[p] != projected[p]]
    if extra or missing or different:
        save(ART / label / 'rootfs-oci-mismatch.json', {'extra': sorted(extra), 'missing': sorted(missing), 'different': sorted(different)})
        raise ValueError('exported rootfs does not match verified OCI layers')
    save(ART / label / 'rootfs-inventory.json', actual)
    return binding, actual


def verify_base(label):
    manifest_raw = registry('library/php', 'sha256:' + BASE)
    manifest = json.loads(manifest_raw)
    config_raw = registry('library/php', manifest['config']['digest'], 'blobs')
    config = json.loads(config_raw)
    acquisition = oci(SCRATCH / label / 'oci')
    count = len(manifest['layers'])
    if acquisition['config']['rootfs']['diff_ids'][:count] != config['rootfs']['diff_ids']:
        raise ValueError('acquisition not based on pinned official rootfs')
    # Prove the signature-verification keyring is inherited unchanged from the
    # exact official base rather than furnished by the acquisition stage.
    base_manifest = dict(acquisition['manifest'], layers=acquisition['manifest']['layers'][:count])
    inherited = layer_inventory(SCRATCH / label / 'oci', base_manifest)
    keypath = 'usr/share/keyrings/debian-archive-keyring.gpg'
    current = read(SCRATCH / label / 'rootfs' / keypath)
    retained = read(SCRATCH / label / 'rootfs/usr/local/share/edufy-native-authority/debian-archive-keyring.gpg')
    if inherited[keypath] != {'type': 'regular_file', 'sha256': sha(current)} or current != retained:
        raise ValueError('trusted base keyring mismatch')
    write(ART / 'official-base/manifest.json', manifest_raw)
    write(ART / 'official-base/config.json', config_raw)
    save(ART / label / 'base-binding.json', {'manifest_sha256': BASE, 'config_sha256': sha(config_raw),
         'inherited_diff_ids': config['rootfs']['diff_ids'], 'keyring_sha256': sha(current)})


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


def lock_acquisition(label):
    verify_rootfs(label)
    verify_base(label)
    rootfs = SCRATCH / label / 'rootfs'
    evidence = rootfs / 'usr/local/share/edufy-native-authority'
    lists = evidence / 'apt-lists'
    releases = list(lists.glob('*_InRelease'))
    if len(releases) != 1:
        raise ValueError('signed Release cardinality')
    release = read(releases[0], INRELEASE)
    keyring = evidence / 'debian-archive-keyring.gpg'
    command(label + '-gpgv', ['gpgv', '--keyring', str(keyring), str(releases[0])])
    sums = release_hashes(release)
    indexes = list(lists.glob('*_main_binary-amd64_Packages*'))
    if len(indexes) != 1:
        raise ValueError('Packages index cardinality')
    index = indexes[0]
    if index.suffix == '.lz4':
        _, index_raw = command(label + '-index-decompress', ['/usr/lib/apt/apt-helper', 'cat-file', str(index)])
    else:
        index_raw = read(index)
    if (sha(index_raw), len(index_raw)) != sums['main/binary-amd64/Packages']:
        raise ValueError('signed package index mismatch')
    entries = package_entries(index_raw)
    packages = []
    for number, deb in enumerate(sorted((rootfs / 'var/cache/apt/archives').glob('*.deb'))):
        _, raw = command(label + '-deb-' + str(number), ['dpkg-deb', '-f', str(deb), 'Package', 'Version', 'Architecture'])
        fields = dict(line.split(': ', 1) for line in raw.decode().splitlines())
        key = (fields['Package'], fields['Version'], fields['Architecture'])
        item = entries[key]
        digest = sha(read(deb))
        if digest != item['SHA256'] or len(read(deb)) != int(item['Size']):
            raise ValueError('downloaded deb differs from signed index')
        packages.append({'name': key[0], 'version': key[1], 'architecture': key[2],
                         'filename': item['Filename'], 'sha256': digest, 'local_filename': deb.name})
    if not packages:
        raise ValueError('empty Debian closure')
    binding = oci(SCRATCH / label / 'oci')
    lock = {'inrelease_sha256': INRELEASE, 'signature_verification': label + '-gpgv',
            'keyring_sha256': sha(read(keyring)), 'packages_index_sha256': sha(index_raw),
            'packages': packages, 'oci_manifest_sha256': binding['oci_manifest_sha256'],
            'oci_config_sha256': binding['oci_config_sha256']}
    save(ART / label / 'debian-lock.json', lock)
    write(ART / label / 'Packages', index_raw)
    write(ART / label / 'InRelease', release)
    write(ART / label / 'debian-archive-keyring.gpg', read(keyring))
    save(ART / label / 'oci-binding.json', binding)
    return lock


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('operation', choices=['prepare', 'validate', 'builder', 'acquire', 'offline-experiment'])
    args = parser.parse_args()
    try:
        if args.operation in ['prepare', 'validate']:
            save(ART / (args.operation + '.json'), context(args.operation == 'prepare'))
        elif args.operation == 'builder':
            create_builder()
        elif args.operation == 'acquire':
            if build('acquisition', 'acquisition', 'default'):
                raise ValueError('historical acquisition failed; no mirror fallback')
            lock_acquisition('acquisition')
        else:
            lock = json.loads(read(ART / 'acquisition/debian-lock.json'))
            if lock['inrelease_sha256'] != INRELEASE:
                raise ValueError('acquisition lock changed')
            code = build('offline-experiment', 'cli-candidate', 'none')
            save(ART / 'offline-experiment/result.json', {'exit_code': code,
                'scope': 'offline cache compatibility experiment; no authority'})
    except (ValueError, OSError, KeyError) as error:
        parser.exit(2, f'rejected: {error}\n')


if __name__ == '__main__':
    main()

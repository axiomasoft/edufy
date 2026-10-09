#!/usr/bin/env python3
"""Independent initial controls checks only; no Docker or native execution."""
import copy
import hashlib
import importlib.util
import io
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import unittest

ROOT = Path('/home/vostrikov/projects/edufy')
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT = PLAN / 'artifacts/A2/native-build-initial-controls-review'
AUTHOR = PLAN / 'artifacts/A2/native-sourcefree-build-implementation'
SCRATCH = ROOT / 'storage/hybrid/native-build-initial-controls-review-82d96f'
def sha(raw):
    return hashlib.sha256(raw).hexdigest()
def save(name, value):
    (OUT / name).write_text(json.dumps(value, indent=2, sort_keys=True) + '\n')
def load_module(name, path):
    spec = importlib.util.spec_from_file_location(name, path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module

assert Path.cwd() == ROOT
assert not SCRATCH.exists() and not SCRATCH.is_symlink()
SCRATCH.mkdir(mode=0o700)
frozen = json.loads((AUTHOR / 'frozen-code.json').read_text())
assert all(sha((ROOT / p).read_bytes()) == digest for p, digest in frozen.items())
evidence = json.loads((AUTHOR / 'checkpoint-evidence-index.json').read_text())
assert all(sha((AUTHOR / p).read_bytes()) == digest for p, digest in evidence.items())
save('initial-readback.json', {'source_hashes': frozen, 'author_evidence_count': len(evidence), 'author_evidence_index_sha256': sha((AUTHOR / 'checkpoint-evidence-index.json').read_bytes())})

try:
    tests = load_module('peer_scoped_tests', ROOT / 'scripts/hybrid/test-native-build-record.py')
    b = tests.build
    b.ART = OUT / 'scoped-suite'
    b.SCRATCH = SCRATCH
    for key, tail in [('HOME', 'home'), ('DOCKER_CONFIG', 'docker-config'), ('BUILDX_CONFIG', 'buildx'), ('TMPDIR', 'tmp')]:
        b.ENV[key] = str(SCRATCH / tail)
    stream = io.StringIO()
    result = unittest.TextTestRunner(stream=stream, verbosity=2).run(unittest.defaultTestLoader.loadTestsFromModule(tests))
    (OUT / 'scoped-suite.log').write_text(stream.getvalue())
    assert result.wasSuccessful()
    independent = []
    def rejects(name, operation):
        try:
            operation()
        except (ValueError, OSError):
            independent.append({'name': name, 'rejected': True})
        else:
            raise AssertionError(name + ' was admitted')
    rejects('parent traversal write', lambda: b.owned(SCRATCH / '..' / 'outside'))
    dangling = SCRATCH / 'dangling-parent'
    dangling.symlink_to(SCRATCH / 'absent', target_is_directory=True)
    rejects('dangling parent symlink', lambda: b.owned(dangling / 'output'))
    dangling.unlink()
    fifo = SCRATCH / 'inert-fifo'
    os.mkfifo(fifo)
    rejects('FIFO read', lambda: b.read(fifo))
    fifo.unlink()
    context_receipt = b.context()
    save('pure-controls.json', {'six_existing_groups': result.testsRun, 'independent_path_checks': independent, 'context_file_count': len(b.expected_files()), 'ini_count': context_receipt['ini_count'], 'reviewed_pins': b.PINS})

    # Sentinel proves only that the frozen orchestration reaches the build
    # function. It raises before any build code, command, Docker or PHP runs.
    class NativeBuildReached(Exception):
        pass
    calls = []
    def sentinel(*args, **kwargs):
        calls.append({'args': list(args), 'kwargs': kwargs})
        raise NativeBuildReached()
    b.build = sentinel
    b.ART = OUT / 'gate-fixtures'
    (b.ART / 'acquisition').mkdir(parents=True)
    lock = json.loads((AUTHOR / 'acquisition/debian-lock.json').read_text())
    variants = {'minimal_unsigned_lock': {'inrelease_sha256': b.INRELEASE}}
    for name in ['empty_packages', 'changed_package_hash', 'changed_oci_config']:
        item = copy.deepcopy(lock)
        if name == 'empty_packages': item['packages'] = []
        if name == 'changed_package_hash': item['packages'][0]['sha256'] = '0' * 64
        if name == 'changed_oci_config': item['oci_config_sha256'] = '0' * 64
        variants[name] = item
    gate = []
    old_argv = sys.argv
    for name, item in variants.items():
        (b.ART / 'acquisition/debian-lock.json').write_text(json.dumps(item))
        sys.argv = ['build-native-authority.py', 'offline-experiment']
        try:
            b.main()
        except NativeBuildReached:
            gate.append({'case': name, 'native_build_call_reached': True, 'native_build_executed': False, 'call': calls[-1]})
        else:
            raise AssertionError('unexpected gate behavior')
    sys.argv = old_argv
    save('lock-gate-sentinel.json', {'scope': 'orchestration only; no native build execution or output acceptance', 'cases': gate})

    # Independent read-only verification of retained acquisition bytes.
    acq = AUTHOR / 'acquisition'
    release = (acq / 'InRelease').read_bytes()
    packages = (acq / 'Packages').read_bytes()
    assert sha(release) == b.INRELEASE
    assert b.release_hashes(release)['main/binary-amd64/Packages'] == (sha(packages), len(packages))
    entries = b.package_entries(packages)
    rootfs = ROOT / 'storage/hybrid/native-sourcefree-build-20261009-6b4a7d/acquisition/rootfs'
    debs = sorted((rootfs / 'var/cache/apt/archives').glob('*.deb'))
    assert {p.name for p in debs} == {item['local_filename'] for item in lock['packages']}
    assert len(debs) == len(lock['packages']) == 60
    for item in lock['packages']:
        entry = entries[(item['name'], item['version'], item['architecture'])]
        assert item['filename'] == entry['Filename'] and item['sha256'] == entry['SHA256']
        raw = b.read(rootfs / 'var/cache/apt/archives' / item['local_filename'])
        assert sha(raw) == item['sha256'] and len(raw) == int(entry['Size'])
    argv = ['gpgv', '--keyring', str(acq / 'debian-archive-keyring.gpg'), str(acq / 'InRelease')]
    env = {'PATH': '/usr/bin:/bin', 'HOME': str(SCRATCH / 'home'), 'GNUPGHOME': str(SCRATCH / 'gnupg'), 'LC_ALL': 'C'}
    (SCRATCH / 'gnupg').mkdir(mode=0o700)
    verified = subprocess.run(argv, cwd=ROOT, env=env, capture_output=True, timeout=30)
    (OUT / 'gpgv.stdout').write_bytes(verified.stdout)
    (OUT / 'gpgv.stderr').write_bytes(verified.stderr)
    assert verified.returncode == 0
    save('signed-lock-readback.json', {'argv': argv, 'cwd': str(ROOT), 'environment': env, 'exit_code': verified.returncode, 'stdout_sha256': sha(verified.stdout), 'stderr_sha256': sha(verified.stderr), 'deb_count': len(debs), 'inrelease_sha256': sha(release), 'packages_sha256': sha(packages), 'lock_sha256': sha((acq / 'debian-lock.json').read_bytes()), 'scope': 'signed index and exact retained deb bytes; inherited base trust still requires computed OCI diff_ids'})
finally:
    shutil.rmtree(SCRATCH)
    assert not SCRATCH.exists() and not SCRATCH.is_symlink()
    assert all(sha((ROOT / p).read_bytes()) == digest for p, digest in frozen.items())
    assert all(sha((AUTHOR / p).read_bytes()) == digest for p, digest in evidence.items())
    save('final-readback.json', {'source_hashes': frozen, 'author_evidence_count': len(evidence), 'source_and_author_evidence_unchanged': True, 'scratch_absent': str(SCRATCH), 'reviewer_docker_network_db_product_php_native_build_resources': 0})
print('six existing groups PASS; 3 independent path checks PASS; 4 malformed locks reach stopped build sentinel; signed 60-deb readback PASS; cleanup PASS')

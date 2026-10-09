#!/usr/bin/env python3
"""Copy-only helper byte substitution; no mutation of reviewed proof inputs."""
import importlib.util
import json
from pathlib import Path
import shutil
ROOT = Path('/home/vostrikov/projects/edufy')
OUT = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-build-initial-controls-review'
SCRATCH = ROOT / 'storage/hybrid/native-build-initial-payload-pin-97d0fa'
assert not SCRATCH.exists() and not SCRATCH.is_symlink()
spec = importlib.util.spec_from_file_location('peer_pin', ROOT / 'scripts/hybrid/build-native-authority.py')
b = importlib.util.module_from_spec(spec)
spec.loader.exec_module(b)
b.SCRATCH, b.ART = SCRATCH, OUT / 'payload-pin-fixture'
for key, tail in [('HOME', 'home'), ('DOCKER_CONFIG', 'docker-config'), ('BUILDX_CONFIG', 'buildx'), ('TMPDIR', 'tmp')]:
    b.ENV[key] = str(SCRATCH / tail)
try:
    module = b.preparer()
    original = module.OUT
    copied = SCRATCH / 'copied-inputs'
    copied.mkdir(parents=True)
    shutil.copyfile(original / 'Dockerfile.proposed', copied / 'Dockerfile.proposed')
    payload = b.read(original / 'build-extensions.sh') + b'\n# inert copied-byte pin substitution\n'
    (copied / 'build-extensions.sh').write_bytes(payload)
    module.OUT = copied
    b.preparer = lambda: module
    files = b.expected_files()
    assert b.sha(files['inputs/build-extensions.sh']) != b.PINS['build-extensions.sh']
    receipt = b.context(prepare=True)
    assert receipt['source_free'] is True
    result = {'scope': 'real imported preparer reads copied upstream inputs; only module OUT path redirected to reviewer scratch, no original proof mutation, no Docker/build', 'expected_helper_pin': b.PINS['build-extensions.sh'], 'consumed_helper_sha256': b.sha(files['inputs/build-extensions.sh']), 'context_source_free_admitted': receipt['source_free'], 'problem': 'preparer verifies REVIEWED helper but expected_files consumes unpinned OUT helper', 'scratch_absent_after_cleanup': str(SCRATCH)}
finally:
    shutil.rmtree(SCRATCH)
    assert not SCRATCH.exists() and not SCRATCH.is_symlink()
(OUT / 'payload-pin-check.json').write_text(json.dumps(result, indent=2, sort_keys=True) + '\n')
print('copied changed helper admitted as source_free despite differing accepted helper pin; no build; own scratch removed')

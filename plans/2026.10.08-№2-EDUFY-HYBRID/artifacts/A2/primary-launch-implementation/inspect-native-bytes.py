#!/usr/bin/env python3
"""Image-native non-PHP byte inspection, separate from product execution."""
import hashlib
import json
import subprocess
from pathlib import Path
ROOT = Path('/home/vostrikov/projects/edufy')
BASE = ROOT / 'storage/hybrid/primary-launch-implementation'
OUT = BASE / 'native-hash-inspection'
OUT.mkdir(exist_ok=True)
native = json.loads((BASE / 'native-audit/native-bytes.json').read_text())
image = native['image_digest']
paths = sorted(native['files'])
argv = ['docker', 'create', '--pull', 'never', '--read-only', '--network', 'none', '--no-healthcheck',
        '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--entrypoint', '/usr/bin/sha256sum', image, *paths]
cid = subprocess.run(argv, capture_output=True, check=True).stdout.decode().strip()
try:
    inspection = subprocess.run(['docker', 'inspect', cid], capture_output=True, check=True)
    config = json.loads(inspection.stdout)[0]
    assert config['Image'] == image and config['Path'] == '/usr/bin/sha256sum' and config['Args'] == paths
    assert config['HostConfig']['ReadonlyRootfs'] and config['HostConfig']['NetworkMode'] == 'none' and not config['Mounts']
    result = subprocess.run(['docker', 'start', '--attach', cid], capture_output=True)
    assert result.returncode == 0
    observed = dict((line.split('  ', 1)[1], line.split('  ', 1)[0]) for line in result.stdout.decode().splitlines())
    assert observed == native['files']
    (OUT / 'inspect.json').write_bytes(inspection.stdout)
    (OUT / 'stdout').write_bytes(result.stdout)
    (OUT / 'stderr').write_bytes(result.stderr)
    (OUT / 'control.json').write_text(json.dumps({'argv': argv, 'container_id': cid, 'exit': result.returncode,
        'observed': observed, 'stdout_sha256': hashlib.sha256(result.stdout).hexdigest(),
        'note': 'Native hash inspection executes no PHP; startup trust remains independent_review_pending.'}, sort_keys=True, indent=2) + '\n')
finally:
    cleanup = subprocess.run(['docker', 'rm', cid], capture_output=True)
    (OUT / 'cleanup.json').write_text(json.dumps({'argv': ['docker', 'rm', cid], 'exit': cleanup.returncode}) + '\n')
    assert cleanup.returncode == 0
print(json.dumps({'actual_image_native_byte_checks': len(observed), 'exit': result.returncode}))

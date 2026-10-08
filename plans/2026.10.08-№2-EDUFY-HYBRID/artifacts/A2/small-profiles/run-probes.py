from pathlib import Path
import hashlib
import json
import sys

ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'scripts/hybrid'))
from artifacts import target_php

roles = [
    ('learning', 'http'), ('learning', 'console'),
    ('public', 'http'), ('public', 'worker'), ('public', 'console'),
    ('admin', 'http'), ('admin', 'console'),
]
receipts = []
for runtime, role in roles:
    argv = [str(OUT / 'probe.php'), runtime, role]
    result = target_php(argv, OUT)
    log = OUT / f'probe-{runtime}-{role}.log'
    log.write_text(result.stdout + result.stderr)
    receipt = {
        'runtime': runtime,
        'process': role,
        'literal_php_argv': argv,
        'exit': result.returncode,
        'log_sha256': hashlib.sha256(log.read_bytes()).hexdigest(),
        'stdout': result.stdout,
        'stderr': result.stderr,
    }
    receipts.append(receipt)
    print(json.dumps({key: receipt[key] for key in ['runtime', 'process', 'exit', 'log_sha256']}))

summary = {
    'status': 'all_small_profile_roles_passed' if all(item['exit'] == 0 for item in receipts) else 'small_profile_role_failures',
    'target_image': 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad',
    'roles': receipts,
    'toolchain': 'target_php using network_mode:none/read-only repository/bounded artifact output mount',
}
(OUT / 'target-role-checks.json').write_text(json.dumps(summary, ensure_ascii=False, indent=2) + '\n')
if not all(item['exit'] == 0 for item in receipts):
    raise SystemExit(1)

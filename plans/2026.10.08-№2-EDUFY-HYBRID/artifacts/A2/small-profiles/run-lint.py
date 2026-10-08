from pathlib import Path
import hashlib
import json
import sys

ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'scripts/hybrid'))
from artifacts import target_php

paths = [
    'Modules/Tutoring/src/TutoringServiceProvider.php',
    'Modules/Showcase/src/ShowcaseServiceProvider.php',
    'Modules/Showcase/routes.php',
    'Modules/Showcase/src/Http/Middleware/RequirePrivateSiteLookup.php',
    'Modules/Showcase/src/Domain/Fsm/EnrollmentRequestMachine.php',
    'Modules/Showcase/src/Domain/Fsm/Policies/EnrollmentRequestPolicy.php',
    'Modules/Showcase/src/Infrastructure/Erasure/ShowcaseErasureHandler.php',
    'Modules/Showcase/src/Infrastructure/Lifecycle/EnrollmentRequestRetentionPolicy.php',
]
receipts = []
for path in paths:
    result = target_php(['-l', str(ROOT / path)], OUT)
    output = result.stdout + result.stderr
    log = OUT / ('lint-' + path.replace('/', '_') + '.log')
    log.write_text(output)
    receipts.append({
        'path': path,
        'sha256': hashlib.sha256((ROOT / path).read_bytes()).hexdigest(),
        'exit': result.returncode,
        'output': output,
        'log_sha256': hashlib.sha256(log.read_bytes()).hexdigest(),
    })
summary = {
    'status': 'target_php_lint_passed' if all(item['exit'] == 0 for item in receipts) else 'target_php_lint_failed',
    'php': '8.5.8',
    'target_image': 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad',
    'files': receipts,
}
(OUT / 'lint-checks.json').write_text(json.dumps(summary, ensure_ascii=False, indent=2) + '\n')
print(json.dumps({'status': summary['status'], 'files': len(paths)}))
if summary['status'] != 'target_php_lint_passed':
    raise SystemExit(1)

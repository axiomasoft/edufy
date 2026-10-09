from pathlib import Path
import importlib.util
import json
import hashlib
import shutil
import sys

root = Path.cwd()
output = Path(__file__).resolve().parent
tag = sys.argv[1] + '-' if len(sys.argv) > 1 else ''
scratch = root / 'storage/hybrid/resume-owner-review'
scratch.mkdir(exist_ok=True)
helper = root / 'scripts/hybrid/artifacts.py'
spec = importlib.util.spec_from_file_location('owner_review_artifacts', helper)
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
control = root / 'storage/hybrid/a2-tooling'
before = set(control.glob('invocation-*'))
preflight = {
    'helper': 'scripts/hybrid/artifacts.py',
    'helper_sha256': hashlib.sha256(helper.read_bytes()).hexdigest(),
    'image': 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad',
    'network': 'none', 'read_only_checkout': True, 'read_only_rootfs': True,
    'ports': [], 'db': False, 'application_boot': False, 'env_file': '/dev/null',
    'probe_sha256': hashlib.sha256((output / 'actual-source-probe.php').read_bytes()).hexdigest(),
}
(output / (tag + 'preflight.json')).write_text(json.dumps(preflight, indent=2) + '\n')
result = module.target_php([str(output / 'actual-source-probe.php')], scratch)
(output / (tag + 'actual-source-target-receipt.json')).write_text(json.dumps({
    'exit': result.returncode, 'stdout': result.stdout, 'stderr': result.stderr,
}, indent=2) + '\n')
print('exit', result.returncode, 'stderr', result.stderr[-1200:])
if result.returncode == 0:
    payload = json.loads(result.stdout)
    (output / (tag + 'actual-source-results.json')).write_text(json.dumps(payload, indent=2) + '\n')
    print(json.dumps({key: value for key, value in payload.items() if key != 'cases'}, indent=2))
    print(json.dumps(payload['cases'][:9], indent=2))
for invocation in set(control.glob('invocation-*')) - before:
    composition = json.loads((invocation / 'compose.json').read_text())
    if not any('resume-owner-review/actual-source-probe.php' in argument for argument in composition['services']['tooling']['command']):
        continue
    destination = output / 'target-invocations' / invocation.name
    destination.mkdir(parents=True, exist_ok=True)
    for item in invocation.iterdir():
        if item.is_file():
            shutil.copyfile(item, destination / item.name)

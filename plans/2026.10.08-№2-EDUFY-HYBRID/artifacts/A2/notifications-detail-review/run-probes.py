from pathlib import Path
import hashlib
import importlib.util
import json

ROOT = Path('/home/vostrikov/projects/edufy')
OUT = Path(__file__).resolve().parent
spec = importlib.util.spec_from_file_location('notification_review_target', ROOT / 'scripts/hybrid/artifacts.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
scratch = ROOT / 'storage/hybrid/notifications-detail-review/probes'
scratch.mkdir(parents=True, exist_ok=True)
receipts = {}
for name, probe in [('container', OUT / 'container-probe.php'), ('declarations', OUT.parent / 'notifications-detail/declarations-probe.php')]:
    result = module.target_php([str(probe)], scratch, {})
    (OUT / (name + '-target.stdout')).write_text(result.stdout)
    (OUT / (name + '-target.stderr')).write_text(result.stderr)
    receipts[name] = {'exit_code': result.returncode, 'runner': str(probe.relative_to(ROOT)), 'runner_sha256': hashlib.sha256(probe.read_bytes()).hexdigest(), 'result': json.loads(result.stdout) if result.returncode == 0 else None}
    print(json.dumps({'probe': name, **receipts[name]}))
receipts['target'] = {'helper': 'scripts/hybrid/artifacts.py::target_php', 'helper_sha256': hashlib.sha256((ROOT / 'scripts/hybrid/artifacts.py').read_bytes()).hexdigest(), 'image': 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad', 'readonly_checkout': True, 'network': 'none', 'database': False, 'owner_boot_or_projection': False}
(OUT / 'target-receipts.json').write_text(json.dumps(receipts, ensure_ascii=False, indent=2) + '\n')
raise SystemExit(int(any(r['exit_code'] != 0 for k, r in receipts.items() if k != 'target')))

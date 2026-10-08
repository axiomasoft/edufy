from pathlib import Path
import hashlib
import importlib.util
import json

ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
assert ROOT == Path('/home/vostrikov/projects/edufy')
spec = importlib.util.spec_from_file_location('a2_artifacts_notifications_detail', ROOT / 'scripts/hybrid/artifacts.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
scratch = ROOT / 'storage/hybrid/notifications-detail/probe'
scratch.mkdir(parents=True, exist_ok=True)
probe = OUT / 'declarations-probe.php'
result = module.target_php([str(probe)], scratch, {})
(OUT / 'declarations-target.stdout').write_text(result.stdout)
(OUT / 'declarations-target.stderr').write_text(result.stderr)
receipt = {'exit_code': result.returncode,
    'status': 'standalone_original_declarations_not_profile_boot',
    'runner_sha256': hashlib.sha256(probe.read_bytes()).hexdigest(),
    'helper_sha256': hashlib.sha256((ROOT / 'scripts/hybrid/artifacts.py').read_bytes()).hexdigest(),
    'image': 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad',
    'helper': 'scripts/hybrid/artifacts.py::target_php(command,writable_root,extra_env=None)',
    'readonly_checkout': True, 'network': 'none', 'database_used': False,
    'stdout_sha256': hashlib.sha256(result.stdout.encode()).hexdigest(),
    'stderr_sha256': hashlib.sha256(result.stderr.encode()).hexdigest(),
    'result': json.loads(result.stdout) if result.returncode == 0 else None}
(OUT / 'declarations-target-receipt.json').write_text(json.dumps(receipt, ensure_ascii=False, indent=2) + '\n')
print(json.dumps({'exit_code': result.returncode, 'result': receipt['result']}))
raise SystemExit(result.returncode)

#!/usr/bin/env python3
"""Bounded target parameter-shape probe; no owner implementation acceptance."""
import hashlib
import importlib.util
import json
from pathlib import Path

ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
spec = importlib.util.spec_from_file_location('academy_correction_target', ROOT / 'scripts/hybrid/artifacts.py')
api = importlib.util.module_from_spec(spec)
spec.loader.exec_module(api)
scratch = ROOT / 'storage/hybrid/academy-detail-correction/optional-probe'
scratch.mkdir(parents=True, exist_ok=True)
probe = OUT / 'optional-probe.php'
result = api.target_php([str(probe)], scratch)
(OUT / 'optional-target.stdout').write_text(result.stdout)
(OUT / 'optional-target.stderr').write_text(result.stderr)
receipt = {'exit_code': result.returncode, 'runner_sha256': hashlib.sha256(probe.read_bytes()).hexdigest(),
           'helper_sha256': hashlib.sha256((ROOT/'scripts/hybrid/artifacts.py').read_bytes()).hexdigest(),
           'scope': 'Actual Container/BoundMethod with parameter-shape prototypes; no Clubs source changes or owner acceptance',
           'command': ['target_php', [str(probe)], str(scratch)], 'network': 'none', 'checkout': 'readonly'}
if result.returncode == 0:
    output = json.loads(result.stdout)
    receipt.update(php=output['php'], cases=len(output['cases']), foreign_objects=output['foreign_objects'], DB=output['DB'],
                   status='PASS_parameter_shape_only')
(OUT / 'optional-target-receipt.json').write_text(json.dumps(receipt, indent=2)+'\n')
print(json.dumps(receipt, indent=2))
raise SystemExit(result.returncode)

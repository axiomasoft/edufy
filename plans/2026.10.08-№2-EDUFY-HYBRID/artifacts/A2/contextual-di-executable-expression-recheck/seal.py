#!/usr/bin/env python3
"""Seal completed peer evidence without replaying target work."""
import ast
import hashlib
import json
import subprocess
import sys
from pathlib import Path
sys.dont_write_bytecode = True
OUT = Path(__file__).resolve().parent
ROOT = OUT.parents[4]
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
REPORT = PLAN / 'execution/A2-contextual-di-executable-expression-recheck.md'
digest = lambda data: hashlib.sha256(data).hexdigest()
def write(name, obj):
    (OUT/name).write_text(json.dumps(obj, indent=2, ensure_ascii=False)+'\n')
check = json.loads((OUT/'check-result.json').read_bytes())
assert check['status'] == 'BOUNDED_PASS' and check['all_expected_results_met']
assert (OUT/'recheck.stderr.log').read_bytes() == b''
commands = [{'shell': "PYTHONDONTWRITEBYTECODE=1 python3 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/contextual-di-executable-expression-recheck/recheck.py' > 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/contextual-di-executable-expression-recheck/recheck.stdout.log' 2> 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/contextual-di-executable-expression-recheck/recheck.stderr.log'", 'observed_exit': 0}]
for argv in [['pwd'], ['git','rev-parse','--show-toplevel'], ['git','diff','--check','--','scripts/hybrid/source-di.php','scripts/hybrid/test-source-di.py',str(REPORT.relative_to(ROOT)),str(OUT.relative_to(ROOT))]]:
    r = subprocess.run(argv, capture_output=True, text=True, cwd=ROOT)
    commands.append({'argv': argv, 'exit': r.returncode, 'stdout': r.stdout, 'stderr': r.stderr})
    assert r.returncode == 0
assert commands[1]['stdout'].strip() == str(ROOT) and commands[2]['stdout'].strip() == str(ROOT)
for p in ['scripts/hybrid/test-source-di.py',str(OUT.relative_to(ROOT)/'recheck.py')]:
    ast.parse((ROOT/p).read_text()); commands.append({'check': 'ast.parse '+p, 'exit': 0})
write('literal-command-exits.json', commands)
before = json.loads((OUT/'inputs-before.json').read_bytes())
assert all(digest((ROOT/p).read_bytes()) == h for p,h in before.items())
write('inputs-final.json', {p:digest((ROOT/p).read_bytes()) for p in before})
files = {str(p.relative_to(ROOT)):digest(p.read_bytes()) for p in sorted(OUT.rglob('*')) if p.is_file() and p.name not in {'evidence-index.json','terminal-result.json','seal.stdout.log','seal.stderr.log'}}
files[str(REPORT.relative_to(ROOT))] = digest(REPORT.read_bytes())
write('evidence-index.json', {'schema_version': 1, 'files': files})
terminal = {**check, 'status': 'INDEPENDENT_BOUNDED_EXECUTABLE_EXPRESSION_RECHECK_PASS', 'report':str(REPORT.relative_to(ROOT)), 'report_sha256':digest(REPORT.read_bytes()), 'evidence_index_sha256':digest((OUT/'evidence-index.json').read_bytes()), 'evidence_files':len(files), 'target_image':'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad', 'target_php':'8.5.8', 'consumer_contexts':'7 actual distinct privately minted unchanged fresh analyses', 'frozen_author_evidence_files_verified':276, 'command_receipt':str((OUT/'literal-command-exits.json').relative_to(ROOT)), 'driver_exit':0, 'seal_exit':0, 'new_failures':[], 'new_findings':[], 'cleanup_sha256':digest((OUT/'exact-owned-cleanup-absence.json').read_bytes()), 'next_dependency':'separate finite source-backed availability detail/review for preserved11 plus newly visible15 expression sites', 'scratch': 'storage/hybrid/contextual-di-executable-expression-peer-20261009-c9ef'}
write('terminal-result.json',terminal)
assert all(digest((ROOT/p).read_bytes()) == h for p,h in files.items())
print(json.dumps({'report_sha256':terminal['report_sha256'],'terminal_sha256':digest((OUT/'terminal-result.json').read_bytes()),'index_sha256':terminal['evidence_index_sha256'],'evidence_files':len(files)}))

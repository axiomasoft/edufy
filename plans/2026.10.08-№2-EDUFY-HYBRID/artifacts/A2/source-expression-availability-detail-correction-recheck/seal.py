#!/usr/bin/env python3
"""Seal this independent review only; protect all author inputs on final readback."""
import hashlib
import json
from pathlib import Path

ROOT = Path('/home/vostrikov/projects/edufy')
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT = PLAN / 'artifacts/A2/source-expression-availability-detail-correction-recheck'
AUTHOR = PLAN / 'artifacts/A2/source-expression-availability-detail-correction'
REPORT = PLAN / 'execution/A2-source-expression-availability-detail-correction-recheck.md'

def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()

def read(path):
    return json.loads(path.read_bytes())

def write(name, obj):
    (OUT / name).write_text(json.dumps(obj, ensure_ascii=False, indent=2) + '\n')

protected = read(AUTHOR / 'inputs-final.json')
assert len(protected) == 630
actual = {path: sha(ROOT / path) for path in protected}
assert actual == protected == read(OUT / 'protected-before.json') == read(OUT / 'protected-after.json')
index = read(AUTHOR / 'evidence-index.json')['files']
assert len(index) == 21 and all(sha(ROOT / p) == h for p, h in index.items())
for folder, count in [('source-expression-availability-detail', 28), ('source-expression-availability-detail-review', 12)]:
    entries = read(PLAN / f'artifacts/A2/{folder}/evidence-index.json')['files']
    assert len(entries) == count and all(sha(ROOT / p) == h for p, h in entries.items())
source14 = read(AUTHOR / 'current-source14.json')
assert len(source14) == 14 and all(sha(ROOT / p) == h for p, h in source14.items())
write('final-protected-readback.json', {'protected_inputs': 630, 'differences': [],
    'correction21_original28_review12_unchanged': True, 'source14_unchanged': True,
    'resources_created': [], 'resources_cleanup': [], 'native_exclusions_disjoint': True})
base = str(OUT.relative_to(ROOT))
write('literal-command-exits.json', {
    'pure_check': {'argv': ['python3', base + '/recheck.py'], 'environment': {'PYTHONDONTWRITEBYTECODE': '1'},
                   'actual_runs': 2, 'exit_codes': [0, 0], 'result': read(OUT / 'check-result.json')},
    'seal': {'argv': ['python3', base + '/seal.py'], 'environment': {'PYTHONDONTWRITEBYTECODE': '1'}, 'exit_code': 0},
    'inspection_errors': [
        {'operation': 'readonly context read requested nonexistent plan status.md; corrected to actual status.json',
         'cat_exit_code': 1, 'enclosing_batched_shell_exit_code': 0},
        {'operation': 'owned reviewer script initially named wrong fourth native exclusion; corrected to docker/php/Dockerfile.cli-authority before final seal',
         'protected_hash_failures': 0}],
    'executed_AST_runtime_mandatory_consumers': 0, 'executed_product_native_DB': 0})
write('terminal-result.json', {
    'status': 'DETAIL_PASS_AV_D1_CLOSED_FOR_PREREQUISITES_ONLY_FULLCHAIN_HELD',
    'finding': 'AV-D1 closed for prerequisite detail only; no implementation or executable availability acceptance',
    'report_sha256': sha(REPORT), 'correction_report_sha256': sha(PLAN / 'execution/A2-source-expression-availability-detail-correction.md'),
    'checks': read(OUT / 'check-result.json'), 'final_protected_inputs': 630,
    'source_edit_leases_granted_by_peer': False, 'implementation_integration_publication': 'HELD',
    'root_may_grant': 'exact23 prerequisite paths with corrected ownership/freeze/discovery/acceptance order',
    'required_before_integration': ['actual final runtime positives and before-effect controls',
        'authentic intrinsic scalar env and strict bound resolver', 'warm actual Foundation helper/global source-and-state route',
        'complete expanded source/newsite/ordinary entrypoint proofs',
        'genuine successful outer direct/staged/reused private-fresh consumers', 'independent final reviews'],
    'scope': 'ONLY EDUFY A2; A3-D4 out of scope', 'resources_created': [], 'cleanup': []})
files = {str(REPORT.relative_to(ROOT)): sha(REPORT)}
for path in sorted(OUT.iterdir()):
    if path.is_file() and path.name != 'evidence-index.json':
        files[str(path.relative_to(ROOT))] = sha(path)
write('evidence-index.json', {'schema_version': 1, 'files': files})
assert all(sha(ROOT / p) == h for p, h in read(OUT / 'evidence-index.json')['files'].items())
print(json.dumps({'status': 'DETAIL_PASS_AV_D1_CLOSED_FOR_PREREQUISITES_ONLY_FULLCHAIN_HELD',
    'index_entries': len(files), 'report_sha256': sha(REPORT), 'terminal_sha256': sha(OUT / 'terminal-result.json'),
    'index_sha256': sha(OUT / 'evidence-index.json'), 'protected_inputs': 630}))

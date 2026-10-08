#!/usr/bin/env python3
"""Independent detail review; tooling-only replay, no product launch authority."""
import ast
import importlib.util
import json
from pathlib import Path
import re
import subprocess
import sys

sys.dont_write_bytecode = True
ROOT = Path(__file__).resolve().parents[5]
assert Path.cwd() == ROOT
assert subprocess.check_output(['git', 'rev-parse', '--show-toplevel'], text=True).strip() == str(ROOT)
sys.path.insert(0, str(ROOT / 'scripts/hybrid'))
from artifacts import canonical, committed, digest, document, target_php

BASE = Path(__file__).resolve().parent
AUTHOR = BASE.parent / 'source-load-v3-detail'
SCRATCH = ROOT / 'storage/hybrid/source-load-v3-review'
SCRATCH.mkdir(parents=True, exist_ok=True)
head = subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()
detail = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID/execution/A2-source-load-order-v3-detail.md'
assert digest(detail.read_bytes()) == '19eb50aa5e6c745aee4dcc1dad7c7977e329703b7a9bb839a0e0d14a6fa13f68'
author = json.loads((AUTHOR / 'detail-evidence.json').read_bytes())
terminal = json.loads((AUTHOR / 'terminal-result.json').read_bytes())
for name, sha in terminal['files'].items():
    assert digest((ROOT / name).read_bytes()) == sha, name
for name, sha in author['common_source_hashes'].items():
    assert digest((ROOT / name).read_bytes()) == sha, name
    assert committed(head, name) == (ROOT / name).read_bytes(), name

def fingerprint(value):
    value = dict(value)
    value.pop('included_files', None)
    value['wrappers'] = sorted(value['wrappers'])
    value['extensions'] = sorted(value['extensions'])
    return digest(canonical(value))

replay = []
for prior in author['checks']:
    output = SCRATCH / prior['case']
    output.mkdir(parents=True, exist_ok=True)
    result = target_php(prior['php_argv'], output)
    row = {'case': prior['case'], 'php_argv': prior['php_argv'], 'compose_argv': result.args,
           'exit': result.returncode, 'stdout': result.stdout, 'stderr': result.stderr,
           'stdout_sha256': digest(result.stdout.encode()), 'stderr_sha256': digest(result.stderr.encode())}
    invocation = Path(result.args[-1]).parent
    row['helper_receipts'] = {name: digest((invocation / name).read_bytes())
                              for name in ['compose.json', 'output.log', 'cleanup.log']}
    assert result.returncode == prior['exit'], row
    assert row['stdout_sha256'] == prior['stdout_sha256'], prior['case']
    # PHP's retained warning carries wall-clock time. Preserve/hash raw bytes,
    # compare only the exact warning content after its logging timestamp.
    without_log_time = lambda value: re.sub(r'^\[[^\]\n]+ UTC\] ', '', value, flags=re.M)
    assert without_log_time(row['stderr']) == without_log_time(prior['stderr']), prior['case']
    if 'value' in prior:
        row['value'] = json.loads(result.stdout)
        assert row['value'] == prior['value'], prior['case']
    replay.append(row)
    print(prior['case'], result.returncode, flush=True)
assert len(replay) == 20
baseline = next(r for r in replay if r['case'] == 'prototype-default')
assert fingerprint(baseline['value']) == author['prototype_fingerprint']
for row in replay:
    if row['case'].startswith('prototype-') and row['case'] != 'prototype-default':
        assert fingerprint(row['value']) != fingerprint(baseline['value'])

spec = importlib.util.spec_from_file_location('review_source_coverage', ROOT / 'scripts/hybrid/source-coverage.py')
api = importlib.util.module_from_spec(spec)
spec.loader.exec_module(api)
output = SCRATCH / 'actual-primary-ast'
output.mkdir(parents=True, exist_ok=True)
native = next(r['value'] for r in replay if r['case'] == 'native-inventory')
request = {'root': '/app', 'paths': ['artisan', 'public/index.php', 'bootstrap/runtime.php', 'bootstrap/app.php'],
           'mode': 'analysis', 'native': native}
(output / 'request.json').write_bytes(canonical(request) + b'\n')
data = api._target_scan(output / 'request.json', output)
assert data == (AUTHOR / 'actual-primary-ast.json').read_bytes()
(BASE / 'actual-primary-ast.json').write_bytes(data)
parsed = json.loads(data)
assert all(v['parse_status'] == 'parsed' for v in parsed['php_files'].values())
preflight = {key: value for key, value in parsed['sites'].items()
             if value['resolved_target'] == 'edufy_runtime_preflight'}
assert len(preflight) == 3
assert all(parsed['symbols']['lookups'][key]['status'] == 'exact_name_availability_pending'
           for key in preflight)
artisan = {key: value for key, value in preflight.items() if value['path'] == 'artisan'}
assert set(artisan) == {'fb16c90c2392eba7a6f027f599c2d740111609dcfb2631e3a51705f688f14fb3'}

tree = ast.parse((ROOT / 'scripts/hybrid/source-coverage.py').read_bytes())
functions = {node.name: node for node in tree.body if isinstance(node, ast.FunctionDef)}
api_facts = {name: {'line': node.lineno, 'args': [arg.arg for arg in node.args.args],
                  'keyword_only': [arg.arg for arg in node.args.kwonlyargs]}
             for name, node in functions.items() if name in author['api']}
assert api_facts == author['api']
analysis_text = ast.get_source_segment((ROOT / 'scripts/hybrid/source-coverage.py').read_text(), functions['_analysis'])
assert "path.endswith('.php')" in analysis_text
assert 'artisan' not in analysis_text
staged_text = ast.get_source_segment((ROOT / 'scripts/hybrid/source-coverage.py').read_text(), functions['verify_staged_gate'])
assert staged_text.count('_analysis(') == 1
assert '_verified_symbols=source_inventory' in staged_text

manifest = document(head, 'artifacts')
composition = document(head, 'composition')
unique = {source['path']: source['sha256'] for profile in manifest['profiles'].values() for source in profile['source_files']}
assert len(unique) == 1960
for path, sha in unique.items():
    assert digest(committed(head, path)) == sha, path
assert all(profile['source_edges_status'] == 'pending' for profile in manifest['profiles'].values())
launch_paths = ['architecture/manifests/launches.json', 'scripts/hybrid/primary-launch.py',
                'scripts/hybrid/launches.schema.json', 'architecture/authority/php-cli-startup-v1.json',
                'scripts/hybrid/source-load-state.php']
assert not any((ROOT / path).exists() for path in launch_paths)
fixed = list(author['common_source_hashes']) + ['docker/php/Dockerfile', 'docker/php/php.ini',
    'docker/php/entrypoint.d/20-init-storage-permissions.sh', 'scripts/hybrid/composer-projection.php']
for path in fixed:
    assert (ROOT / path).read_bytes() == committed(head, path), path
receipt = {'status': 'PASS_DETAIL_DEPENDENCY_CONTRACT_ONLY', 'head': head,
    'cwd': str(ROOT), 'git_root': str(ROOT), 'author_detail_sha256': digest(detail.read_bytes()),
    'author_receipt_hashes': {path.name: digest(path.read_bytes()) for path in [AUTHOR / 'detail-evidence.json', AUTHOR / 'terminal-result.json']},
    'api': api_facts, 'default_inventory_omits_artisan': True, 'explicit_artisan_parse': 'PASS',
    'preflight_sites_pending': preflight, 'source_manifest_unique_paths': len(unique),
    'all_source_owner_statuses': 'pending', 'composition_process_fields': {role: sorted(process) for role, process in composition['profiles']['learning']['processes'].items()},
    'proposed_launch_paths_absent': launch_paths, 'actual_target_calls': 21,
    'prior_harness_attempt_target_calls': 2, 'review_total_target_calls': 23,
    'prior_attempt_limit': 'First harness stopped on timestamp-sensitive stderr comparison after historical-1; the complete rerun preserves actual stderr and compares the warning body. No proposal or source change.',
    'product_primary_executions': 0, 'covered_product_positives': 0,
    'source_hashes': {path: digest((ROOT / path).read_bytes()) for path in fixed},
    'launch_dependency_values_accepted': False, 'launch_implementation_present': False,
    'availability_implementation_accepted': False, 'production_grant': 'none',
    'replay': replay, 'explicit_scanner_result_sha256': digest(data),
    'limits': 'Twenty tooling/standalone replays plus one offline AST scanner capture; no product bootstrap, no authority/schema negative implementation suite, no HTTP/FPM or whole-stage proof.'}
(BASE / 'review-receipt.json').write_bytes(canonical(receipt) + b'\n')
print('PASS detail dependency contract; 21 tooling target calls; 0 product launches', flush=True)

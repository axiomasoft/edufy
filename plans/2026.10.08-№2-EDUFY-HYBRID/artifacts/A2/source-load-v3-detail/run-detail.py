#!/usr/bin/env python3
"""Detail-owned experiments only. No availability acceptance or product execution."""
import ast, json, subprocess, sys
from pathlib import Path
sys.dont_write_bytecode = True
ROOT = Path(__file__).resolve().parents[5]
sys.path.insert(0, str(ROOT / 'scripts/hybrid'))
from artifacts import target_php, canonical, digest, document, committed
BASE = Path(__file__).resolve().parent
SCRATCH = ROOT / 'storage/hybrid/source-load-v3-detail'
OLD = BASE.parent / 'source-load-order'
REVIEW = BASE.parent / 'source-load-v2-review'
assert Path.cwd() == ROOT
checks = []
def fingerprint(value):
    value = dict(value)
    value.pop('included_files', None)
    value['wrappers'] = sorted(value['wrappers'])
    value['extensions'] = sorted(value['extensions'])
    return digest(canonical(value))
def invoke(name, argv, expected=0, json_response=True):
    output = SCRATCH / name
    output.mkdir(parents=True, exist_ok=True)
    result = target_php(argv, output)
    row = {'case': name, 'php_argv': argv, 'compose_argv': result.args,
           'exit': result.returncode, 'stdout': result.stdout, 'stderr': result.stderr,
           'stdout_sha256': digest(result.stdout.encode()), 'stderr_sha256': digest(result.stderr.encode())}
    checks.append(row)
    assert result.returncode == expected, row
    if json_response:
        row['value'] = json.loads(result.stdout)
    print(name, result.returncode, flush=True)
    return row
historical = json.loads((OLD / 'startup-target-semantics-v2.json').read_bytes())
for index, prior in enumerate(historical['checks']):
    row = invoke('historical-' + str(index), prior['php_argv'])
    row['initial_fingerprint'] = fingerprint(row['value']['initial_state'])
    assert row['initial_fingerprint'] == prior['experimental_premise_checks']['canonical_initial_fingerprint']
    if index == 2:
        assert not row['value']['compile_function_exists']
        assert row['value']['disk_hash_before'] == row['value']['disk_hash_after']
        assert sorted(row['value']['initial_state']['wrappers']) == sorted(row['value']['wrappers_after_replace'])
invoke('original-SL-D1-wrapper', [str(BASE.parent / 'source-load-detail-review/wrapper-challenge.php')], 255, False)
prototype = REVIEW / 'collector-prototype.php'
baseline = invoke('prototype-default', [str(prototype)])
baseline_fp = fingerprint(baseline['value'])
for name, argv in [
    ('harmless-prepend', ['-d', 'auto_prepend_file=' + str(OLD / 'fixtures/startup-prepend.php'), str(prototype)]),
    ('preseed', ['-d', 'auto_prepend_file=' + str(OLD / 'fixtures/startup-preseed.php'), str(prototype)]),
    ('wrapper-prepend', ['-d', 'auto_prepend_file=' + str(REVIEW / 'prepend-wrapper.php'), str(prototype)]),
    ('autoloader', ['-d', 'auto_prepend_file=' + str(REVIEW / 'prepend-autoload.php'), str(prototype)]),
    ('user-symbol', ['-d', 'auto_prepend_file=' + str(REVIEW / 'prepend-symbol.php'), str(prototype)]),
    ('opcache', ['-d', 'opcache.enable_cli=1', str(prototype)]),
    ('append', ['-d', 'auto_append_file=' + str(OLD / 'fixtures/startup-prepend.php'), str(prototype)]),
    ('disabled-functions', ['-d', 'disable_functions=exec', str(prototype)]),
]:
    row = invoke('prototype-' + name, argv)
    row['diagnostic_fingerprint'] = fingerprint(row['value'])
    assert row['diagnostic_fingerprint'] != baseline_fp
invoke('native-primary-semantics', [str(REVIEW / 'primary-semantics.php')], 0, False)
invoke('same-primary-wrapper-prepend', ['-d', 'auto_prepend_file=' + str(REVIEW / 'prepend-primary-wrapper.php'),
                                      str(REVIEW / 'primary-semantics.php')], 255, False)
assert len(checks) == 19
# Actual scanner can parse exact extensionless primary; it does not execute it.
native = invoke('native-inventory', [str(ROOT / 'tests/Architecture/Runtime/SourceCoverage/internal-symbols.php')])['value']
import importlib.util
module_spec = importlib.util.spec_from_file_location('source_load_v3_scan', ROOT / 'scripts/hybrid/source-coverage.py')
coverage_api = importlib.util.module_from_spec(module_spec)
module_spec.loader.exec_module(coverage_api)
scan_output = SCRATCH / 'actual-primary-ast'
scan_output.mkdir(parents=True, exist_ok=True)
request = {'root': '/app', 'paths': ['artisan', 'public/index.php', 'bootstrap/runtime.php', 'bootstrap/app.php'],
           'mode': 'analysis', 'native': native}
(scan_output / 'request.json').write_bytes(canonical(request) + b'\n')
data = coverage_api._target_scan(scan_output / 'request.json', scan_output)
parsed = json.loads(data)
assert all(v['parse_status'] == 'parsed' for v in parsed['php_files'].values())
(BASE / 'actual-primary-ast.json').write_bytes(data)
# API and immutable authority observations are code facts, never launch authority.
tree = ast.parse((ROOT / 'scripts/hybrid/source-coverage.py').read_bytes())
api = {node.name: {'line': node.lineno, 'args': [a.arg for a in node.args.args],
                 'keyword_only': [a.arg for a in node.args.kwonlyargs]}
       for node in tree.body if isinstance(node, ast.FunctionDef)
       and node.name in {'_analysis', 'scan', 'source_symbols', 'verify_coverage', 'verify_staged_gate', 'trusted_execute'}}
head = subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()
manifest = document(head, 'artifacts')
profiles = document(head, 'profiles')
composition = document(head, 'composition')
primary_checks = {}
for runtime in ['learning', 'school', 'files', 'government']:
    spec = manifest['profiles'][runtime]
    entries = [s for s in spec['source_files'] if s['path'] in {'artisan', 'public/index.php'}]
    assert len(entries) == 2
    for entry in entries:
        assert digest(committed(head, entry['path'])) == entry['sha256'] == digest((ROOT / entry['path']).read_bytes())
    profile = next(p for p in profiles['profiles'] if p['id'] == runtime)
    primary_checks[runtime] = {'entries': entries, 'process_roles': profile['process_roles'],
        'source_manifest_sha256': digest(canonical(spec['source_files'])),
        'process_fields': {role: sorted(value) for role, value in composition['profiles'][runtime]['processes'].items()}}
fixed = ['scripts/hybrid/source-coverage.py', 'scripts/hybrid/source-symbols.php',
         'scripts/hybrid/source-scan.php', 'scripts/hybrid/artifacts.py',
         'docker/compose.hybrid-tooling.yaml', 'scripts/hybrid/source-coverage.schema.json',
         'tests/Architecture/Runtime/SourceCoverage/internal-symbols.php',
         'tests/Architecture/Runtime/SourceCoverage/entrypoint-runner.php',
         'public/index.php', 'artisan', 'bootstrap/runtime.php', 'bootstrap/app.php']
hashes = {name: digest((ROOT / name).read_bytes()) for name in fixed}
for name in fixed[-6:-4]:
    assert (ROOT / name).read_bytes() == committed(head, name)
prior_receipts = [REVIEW / 'target-replay.json', REVIEW / 'process-boundary-repro.json',
                 BASE.parent / 'source-load-detail-review/wrapper-challenge-result.json']
receipt = {'status': 'DETAIL_ONLY_AVAILABILITY_UNFINISHED_NO_PRIMARY_AUTHORITY',
    'head': head, 'historical_manifest_revision': '31a6a6b697b69d084b15a1edc1d8a8f365f96985',
    'historical_unique_positive_paths': len({s['path'] for p in manifest['profiles'].values() for s in p['source_files']}),
    'checks': checks, 'actual_target_calls': 21,
    'prototype_fingerprint': baseline_fp, 'api': api, 'immutable_primary_checks': primary_checks,
    'actual_primary_ast_sha256': digest(data), 'common_source_hashes': hashes,
    'retained_review_receipts': {str(p.relative_to(ROOT)): digest(p.read_bytes()) for p in prior_receipts},
    'product_primary_executions': 0, 'actual_covered_product_primary_positives': 0,
    'collection_limit': 'All snapshots are tooling CLI diagnostics; all 19 original cases retained. Actual scanner parses artisan but default inventory excludes it.'}
(BASE / 'detail-evidence.json').write_bytes(canonical(receipt) + b'\n')
print('DETAIL ONLY; 21 target calls; no product primary authority', digest((BASE / 'detail-evidence.json').read_bytes()), flush=True)

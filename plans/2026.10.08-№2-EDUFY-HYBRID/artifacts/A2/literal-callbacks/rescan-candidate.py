#!/usr/bin/env python3
"""Compare exact immutable old tooling with fresh callback scan; never promote."""
import copy
import gzip
import json
from collections import Counter
from pathlib import Path
import sys

PROJECT = Path(__file__).resolve().parents[5]
sys.path.insert(0, str(PROJECT / 'scripts/hybrid'))
import artifacts as a

c = a.source_coverage_api()
scratch = a.ROOT / 'storage/hybrid/source-coverage/literal-callbacks'
c.SCRATCH_ROOT = scratch
evidence = Path(__file__).resolve().parent
baseline_tools = scratch / 'baseline-tools/scripts/hybrid'
root = scratch / 'baseline-tools/candidate-learning'
native = c.internal_symbols(php='target', scratch=scratch)
a.write_json(evidence / 'native-inventory.json', native)
paths = sorted(path for path in a.file_inventory(root) if path.endswith('.php'))
request_path = scratch / 'baseline-scan-request.json'
a.write_json(request_path, {'root': '/app/' + root.relative_to(a.ROOT).as_posix(),
    'paths': paths, 'mode': 'analysis', 'native': native})
baseline_output = scratch / 'baseline-scan-result.json'
capture = ('$request=$argv[1];$output=$argv[2];$scanner=$argv[3];'
    '$argv=[$scanner,"--input",$request];ob_start();require $scanner;'
    '$bytes=ob_get_clean();'
    'if(file_put_contents($output,$bytes)!==strlen($bytes)){throw new RuntimeException("Scanner capture write failed");}'
    'echo json_encode(["sha256"=>hash("sha256",$bytes),"bytes"=>strlen($bytes)],JSON_THROW_ON_ERROR)."\\n";')
result = a.target_php(['-r', capture, '--', str(request_path), str(baseline_output),
    str(baseline_tools / 'source-scan.php')], scratch)
a.require(result.returncode == 0, 'Immutable baseline scanner failed: ' + result.stderr[-2000:])
a.require(baseline_output.is_file() and not baseline_output.is_symlink()
    and baseline_output.resolve() == baseline_output, 'Missing/unsafe baseline capture result')
a.require(json.loads(result.stdout) == {'sha256': a.digest(baseline_output.read_bytes()),
    'bytes': len(baseline_output.read_bytes())}, 'Baseline output file drift')
baseline = json.loads(baseline_output.read_bytes())
old_symbols = baseline.pop('symbols')
a.write_json(evidence / 'baseline-command-final.json', {'argv': result.args, 'php_argv': [str(baseline_tools / 'source-scan.php'), '--input', str(request_path)],
    'exit': result.returncode, 'stdout_sha256': a.digest(result.stdout.encode()),
    'output_file_sha256': a.digest(baseline_output.read_bytes()), 'stderr': result.stderr,
    'scanner_sha256': a.digest((baseline_tools / 'source-scan.php').read_bytes()),
    'helper_sha256': a.digest((baseline_tools / 'source-symbols.php').read_bytes()),
    'relocation': 'Exact cf9f998 tool bytes in own baseline-tools; parser-only vendor symlink to existing project vendor. Same candidate root; no source rewrite.'})
coverage, symbols, fresh_native = c._analysis(root, php='target', scratch=scratch, _include_native=True)
a.require(native == fresh_native, 'Native target inventory drifted during comparison')

def physical(scan):
    return {(s['path'], tuple(s['byte_span']), s['token_kind'], s['enclosing_symbol']): s for s in scan['sites'].values()}

old, new = physical(baseline), physical(coverage)
a.require(set(old) <= set(new), 'An original physical site disappeared')
a.require(all(old[key] == new[key] for key in old), 'Original physical site/target changed')
added = set(new) - set(old)
a.require(all(new[key]['token_kind'] == 'literal_function_callback' for key in added), 'Unexpected additive site kind')
a.require({p: x['sha256'] for p, x in baseline['php_files'].items()} == symbols['php_files'], 'Candidate PHP bytes drifted')
a.require(old_symbols['functions'] == symbols['functions'] and old_symbols['constants'] == symbols['constants'], 'Declarations drifted')

summary = {
    'revision': 'cf9f99867c2b81fe2bac60c9e0cea69dffff14b0',
    'source_pin_revision': 'd76222e99ce5cd8c1e165b69b5acc72621acbb26',
    'package_input': 'storage/hybrid/source-coverage/packages/inputs-8e2ebb293e205c25b35e18534aff1db25a2dddde590b969a995baf2d0f658ce4.json',
    'root_lock_sha256': a.read_json(root / 'artifact.json')['root_lock_sha256'],
    'projected_lock_sha256': a.digest((root / 'composer.lock').read_bytes()),
    'candidate_receipt_sha256': a.digest((root / 'artifact.json').read_bytes()),
    'candidate_state': a.read_json(root / 'artifact.json')['source_gate_state'],
    'php_files': len(coverage['php_files']), 'baseline_sites': len(baseline['sites']), 'sites': len(coverage['sites']),
    'added_callback_sites': len(added), 'original_site_targets_unchanged': True,
    'vendor_php': sum(p.startswith('vendor/') for p in coverage['php_files']),
    'generated_composer_php': sum(p.startswith('vendor/composer/') for p in coverage['php_files']),
    'parse_errors': [p for p, m in coverage['php_files'].items() if m['parse_status'] != 'parsed'],
    'baseline_unresolved': sum(s['resolved_target'] is None for s in baseline['sites'].values()),
    'unresolved': sum(s['resolved_target'] is None for s in coverage['sites'].values()),
    'unresolved_by_kind': dict(Counter(s['token_kind'] for s in coverage['sites'].values() if s['resolved_target'] is None)),
    'lookup_statuses': dict(Counter(v['status'] for v in symbols['lookups'].values())),
    'pending_lookups_by_kind': dict(Counter(v['symbol_kind'] for v in symbols['lookups'].values()
        if v['status'] not in {'native', 'same_file_function', 'same_file_prior_const'})),
    'baseline_runtime_producers': dict(Counter(v['mechanism'] for v in old_symbols['runtime_producers'])),
    'runtime_producers': dict(Counter(v['mechanism'] for v in symbols['runtime_producers'])),
    'callbacks': len(symbols['callbacks']),
    'callback_dispositions': dict(Counter(v['disposition'] for v in symbols['callbacks'].values())),
    'callback_lookup_statuses': dict(Counter(symbols['lookups'].get(k, {}).get('status', 'invalid_literal') for k in symbols['callbacks'])),
    'runtime_callback_dispositions': {
        'audited_literal_function_lookup': sum(v['disposition'] == 'literal_function_lookup' for v in symbols['callbacks'].values()),
        'pending': sum(v['mechanism'] == 'runtime_callback' for v in symbols['runtime_producers'])
            - sum(v['disposition'] == 'literal_function_lookup' for v in symbols['callbacks'].values())},
    'php_bytes_sha256': a.digest(a.canonical(symbols['php_files'])),
    'php_inventory_sha256': a.digest(a.canonical(coverage['php_files'])),
    'sites_sha256': a.digest(a.canonical(coverage['sites'])),
    'symbols_sha256': a.digest(a.canonical(symbols)), 'scanner': coverage['scanner'],
    'status': 'quarantined_real_candidate_source_closure_pending',
}
a.write_json(evidence / 'callback-examples.json', [{'site': coverage['sites'][key], 'descriptor': value,
    'lookup': symbols['lookups'].get(key)} for key, value in symbols['callbacks'].items()])

# Full gate is intentionally RED: exact fresh syntactic targets are supplied,
# unresolved targets remain null and unavailable lookups gain no accepted flag.
classified = copy.deepcopy(coverage)
edges = {}
companions = {v['string_site_id'] for v in symbols['callbacks'].values()
    if v['disposition'] == 'literal_function_lookup' and v['string_site_id'] is not None}
for key, site in classified['sites'].items():
    kind = site['token_kind']
    if kind in c.NONLOADING:
        classified['classifications'][key] = {'load_stage': 'declaration', 'resolution': 'nonloading',
            'nonloading_reason': c.NONLOADING[kind]}
        continue
    stage = 'declaration' if kind in {'inheritance', 'trait', 'attribute', 'type'} or kind.startswith('declaration_') else 'active_resolution'
    lookup = symbols['lookups'].get(key, {})
    resolution = 'source' if lookup.get('status') in {'same_file_function', 'same_file_prior_const'} else 'internal'
    classified['classifications'][key] = {'load_stage': stage, 'resolution': resolution, 'edge_id': key}
    edges[key] = {'source': {'path': site['path'], 'sha256': classified['php_files'][site['path']]['sha256']},
        'target': lookup['selected'] if key in companions else site['resolved_target'], 'load_stage': stage}
inspection = a.invoke_projection('inspect', root / 'artifact.json', root, None, 'target')
try:
    c.verify_staged_gate(root, classified, edges, a.read_json(root / 'runtime/composition.json'), 'learning', inspection,
        a.read_json(root / 'runtime/packages.json')['packages'], php='target', scratch=scratch)
except ValueError as error:
    summary['actual_staged_gate'] = {'status': 'rejected_pending', 'reason': str(error)}
else:
    raise AssertionError('Unexpected real candidate source acceptance')

for name, value in [('baseline-unclassified-scan.json', baseline), ('baseline-source-symbols.json', old_symbols),
                    ('current-unclassified-scan.json', coverage), ('source-symbols.json', symbols)]:
    data = a.canonical(value)
    archive = evidence / (name + '.gz')
    archive.write_bytes(gzip.compress(data, mtime=0))
    summary.setdefault('archives', {})[name] = {'path': archive.name,
        'sha256': a.digest(archive.read_bytes()), 'decoded_sha256': a.digest(data)}
a.write_json(evidence / 'candidate-counts.json', summary)
print(json.dumps(summary, sort_keys=True))

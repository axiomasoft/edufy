#!/usr/bin/env python3
"""Repeat the real cb4b280 learning projection scan; never promote acceptance."""
import gzip
import json
from collections import Counter
from pathlib import Path
import sys

PROJECT = Path(__file__).resolve().parents[5]
sys.path.insert(0, str(PROJECT / 'scripts/hybrid'))
import artifacts as a

c = a.source_coverage_api()
scratch = a.ROOT / 'storage/hybrid/source-symbol-resolver'
c.SCRATCH_ROOT = scratch
evidence = Path(__file__).resolve().parent
root = scratch / 'candidate-learning'
coverage, symbols = c._analysis(root, php='target', scratch=scratch)
a.write_json(scratch / 'candidate-current-scan.json', coverage)
a.write_json(scratch / 'candidate-current-symbols.json', symbols)
baseline = a.read_json(scratch / 'baseline-scan.json')
def physical(scan):
    return {(s['path'], tuple(s['byte_span']), s['token_kind'], s['enclosing_symbol']): s for s in scan['sites'].values()}
old, new = physical(baseline), physical(coverage)
assert set(old) == set(new), 'Physical source sites drifted'
assert {p: m['sha256'] for p, m in baseline['php_files'].items()} == symbols['php_files'], 'Candidate PHP bytes drifted'
summary = {
    'revision': 'cb4b28073e19a0feefbdbd2b18059e021adf270e',
    'candidate_receipt_sha256': a.digest((root / 'artifact.json').read_bytes()),
    'candidate_state': a.read_json(root / 'artifact.json')['source_gate_state'],
    'php_files': len(coverage['php_files']), 'sites': len(coverage['sites']),
    'vendor_php': sum(p.startswith('vendor/') for p in coverage['php_files']),
    'generated_composer_php': sum(p.startswith('vendor/composer/') for p in coverage['php_files']),
    'parse_errors': [p for p, m in coverage['php_files'].items() if m['parse_status'] != 'parsed'],
    'baseline_unresolved': sum(s['resolved_target'] is None for s in baseline['sites'].values()),
    'unresolved': sum(s['resolved_target'] is None for s in coverage['sites'].values()),
    'unresolved_by_kind': dict(Counter(s['token_kind'] for s in coverage['sites'].values() if s['resolved_target'] is None)),
    'newly_resolved_by_kind': dict(Counter(new[key]['token_kind'] for key in old
        if old[key]['resolved_target'] is None and new[key]['resolved_target'] is not None)),
    'newly_pending_by_kind': dict(Counter(new[key]['token_kind'] for key in old
        if old[key]['resolved_target'] is not None and new[key]['resolved_target'] is None)),
    'lookup_statuses': dict(Counter(v['status'] for v in symbols['lookups'].values())),
    'pending_lookups_by_kind': dict(Counter(v['symbol_kind'] for v in symbols['lookups'].values()
        if v['status'] not in {'native', 'same_file_function', 'same_file_prior_const'})),
    'function_declarations': sum(len(entries) for entries in symbols['functions'].values()),
    'constant_declarations': sum(len(entries) for entries in symbols['constants'].values()),
    'availability_counts': dict(Counter(entry['availability'] for kind in ['functions', 'constants']
        for entries in symbols[kind].values() for entry in entries)),
    'runtime_producers': dict(Counter(v['mechanism'] for v in symbols['runtime_producers'])),
    'php_bytes_sha256': a.digest(a.canonical(symbols['php_files'])),
    'php_inventory_sha256': a.digest(a.canonical(coverage['php_files'])),
    'sites_sha256': a.digest(a.canonical(coverage['sites'])),
    'symbols_sha256': a.digest(a.canonical(symbols)), 'scanner': coverage['scanner'],
    'status': 'quarantined_real_candidate_source_closure_pending',
}
examples = []
for site_id, lookup in symbols['lookups'].items():
    if lookup['status'] not in {'native', 'same_file_function', 'same_file_prior_const'}:
        examples.append({'site_id': site_id, 'site': coverage['sites'][site_id], 'lookup': lookup})
a.write_json(evidence / 'pending-symbol-examples.json', examples[:80])
edges = {}
for site_id, site in coverage['sites'].items():
    kind = site['token_kind']
    if kind in c.NONLOADING:
        coverage['classifications'][site_id] = {'load_stage': 'declaration', 'resolution': 'nonloading',
            'nonloading_reason': c.NONLOADING[kind]}
        continue
    stage = 'declaration' if kind in {'inheritance', 'trait', 'attribute', 'type'} or kind.startswith('declaration_') else 'active_resolution'
    status = symbols['lookups'].get(site_id, {}).get('status')
    resolution = 'source' if status in {'same_file_function', 'same_file_prior_const'} else 'internal'
    coverage['classifications'][site_id] = {'load_stage': stage, 'resolution': resolution, 'edge_id': site_id}
    edges[site_id] = {'source': {'path': site['path'], 'sha256': coverage['php_files'][site['path']]['sha256']},
        'target': site['resolved_target'], 'load_stage': stage}
inspection = a.invoke_projection('inspect', root / 'artifact.json', root, None, 'target')
try:
    c.verify_staged_gate(root, coverage, edges, a.read_json(root / 'runtime/composition.json'), 'learning', inspection,
        a.read_json(root / 'runtime/packages.json')['packages'], php='target', scratch=scratch)
except ValueError as error:
    summary['actual_staged_gate'] = {'status': 'rejected_pending', 'reason': str(error)}
else:
    raise AssertionError('Unexpected candidate source gate acceptance')
for name, value in [('source-symbols.json', symbols), ('current-unclassified-scan.json', a.read_json(scratch / 'candidate-current-scan.json'))]:
    data = a.canonical(value)
    archive = evidence / (name + '.gz')
    archive.write_bytes(gzip.compress(data, mtime=0))
    summary.setdefault('archives', {})[name] = {'path': archive.name, 'sha256': a.digest(archive.read_bytes()), 'decoded_sha256': a.digest(data)}
a.write_json(evidence / 'candidate-counts.json', summary)
print(json.dumps(summary, sort_keys=True))

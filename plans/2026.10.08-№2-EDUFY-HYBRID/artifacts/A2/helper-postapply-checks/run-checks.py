#!/usr/bin/env python3
"""Fresh checks of applied module; bounded scratch, no source edits or boot."""
import ast
import copy
import importlib.util
import json
from pathlib import Path
import shutil
import subprocess
import sys
from unittest.mock import patch
sys.dont_write_bytecode = True
ROOT = Path('/home/vostrikov/projects/edufy')
OUT = Path(__file__).resolve().parent
OWN = ROOT / 'storage/hybrid/helper-postapply-checks'
SOURCE = ROOT / 'scripts/hybrid/artifacts.py'
EXPECTED = '50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431'
assert Path.cwd() == ROOT
assert subprocess.check_output(['git', 'rev-parse', '--show-toplevel'], text=True).strip() == str(ROOT)
assert subprocess.check_output(['git', 'check-ignore', str(OWN)], text=True).strip()
assert not OWN.exists(), 'Fresh owned lease required'
OWN.mkdir(parents=True)
spec = importlib.util.spec_from_file_location('artifacts', SOURCE)
a = importlib.util.module_from_spec(spec)
sys.modules['artifacts'] = a
spec.loader.exec_module(a)
assert a.digest(SOURCE.read_bytes()) == EXPECTED
original_local = a.local
# Route only a fixed writable control destination, preserving all validations.
def own_local(value, *, exists=True):
    if str(value) == 'storage/hybrid/a2-tooling' and not exists:
        value = OWN / 'tooling'
    return original_local(value, exists=exists)
a.local = own_local
a._BUILD_REPLAY_ROOT = str(OWN / 'replays')
c = a.source_coverage_api()
c.SCRATCH_ROOT = OWN / 'source-scratch'
receipt = {'schema_version': 1, 'cwd': str(ROOT), 'git_root': str(ROOT),
           'source_sha256': EXPECTED, 'actual_applied_module': True,
           'cases': [], 'targets': [], 'commands': [], 'source_gate_calls_during_private_subject': 0,
           'limitations': ['synthetic schema1 fixtures confer no accepted artifact/boot authority',
                           'A2, LA1, LA2, current Academy compatibility, 15 source trees and boots remain pending']}
if '--synthetic-only' in sys.argv:
    receipt = a.read_json(OUT / 'attempt1-check-receipt.json')
    receipt['attempt1'] = {'exit': 1, 'reason': 'Synthetic fixture empty PHP classmap encoded as JSON list; critical production checks all passed', 'script_sha256': a.digest((OUT / 'attempt1-run-checks.py').read_bytes())}
def save(): a.write_json(OUT / 'check-receipt.json', receipt)
def case(name, fn, *, kind='real production call'):
    detail = fn()
    receipt['cases'].append({'name': name, 'kind': kind, 'passed': True, 'detail': detail})
    print('PASS', name, flush=True)
    save()
def reject(fn, expected):
    try: fn()
    except (ValueError, TypeError) as error:
        assert expected in str(error), str(error)
        return {'reason': str(error)}
    raise AssertionError('Unexpected acceptance')
real_run = subprocess.run
def observed_run(argv, **kwargs):
    result = real_run(argv, **kwargs)
    if isinstance(argv, list) and argv[0] == 'docker':
        receipt['commands'].append({'argv': argv, 'exit': result.returncode,
            'stdout_sha256': a.digest((result.stdout or '').encode()),
            'stderr_sha256': a.digest((result.stderr or '').encode())})
    return result

TREE = OWN / 'historical-candidate'
HISTORICAL = ROOT / 'storage/hybrid/primary-launch-implementation/learning-cold'
shutil.copytree(HISTORICAL, TREE)
baseline = a.file_inventory(TREE)
assert a.read_json(TREE / 'artifact.json')['revision'] == 'b8ad741f41cf9b648ca96dab173e642fa45d553b'
receipt['historical_artifact_sha256'] = baseline['artifact.json']
def no_closure():
    receipt['source_gate_calls_during_private_subject'] += 1
    raise AssertionError('Private integrity subject recursed into source gate')
def self_rehash():
    r = a.read_json(TREE / 'artifact.json')
    inv = a.file_inventory(TREE); inv.pop('artifact.json')
    r['files'] = inv
    r['autoload_sha256'] = a.digest(a.canonical({p:h for p,h in inv.items() if p == 'vendor/autoload.php' or p.startswith('vendor/composer/')}))
    a.write_json(TREE / 'artifact.json', r)
def mutated(path, edit, expected):
    p = TREE / path
    old, old_receipt = p.read_bytes(), (TREE / 'artifact.json').read_bytes()
    try:
        edit(p)
        if path != 'artifact.json': self_rehash()
        return reject(lambda: a.verified_build_subject(TREE), expected)
    finally:
        p.write_bytes(old); (TREE / 'artifact.json').write_bytes(old_receipt)
def widen(p):
    r = a.read_json(p); r['allowed_processes'] += ['unreviewed']; a.write_json(p, r)
def forge(p):
    old = p.read_bytes()
    new = old.replace(b'return array(', b"return array(\n 'PostApplyForgedClass' => $baseDir . '/bootstrap/runtime.php',", 1)
    assert old != new
    p.write_bytes(new)

try:
    subprocess.run = observed_run
    if '--synthetic-only' not in sys.argv:
        with patch.object(a, 'source_coverage_api', no_closure):
            case('historical schema0 ordinary verify rejects before PHP', lambda: reject(lambda: a.verify(TREE), 'Quarantined candidate'))
            case('actual schema0 candidate verify with real Composer inspection', lambda: a.verify(TREE, php='target', _candidate=True))
            subject = a.verified_build_subject(TREE)
            case('authentic private subject from fresh locked Composer replay', lambda: {'data': json.loads(subject['data']), 'roles': json.loads(subject['allowed_processes'])})
            case('private subject currentness replays all three Composer operations', lambda: {'identical': a.assert_current_build_subject(subject)['data'] == subject['data']})
            case('copied subject rejected without authority', lambda: reject(lambda: a.assert_current_build_subject(dict(subject)), 'Foreign or stale'))
            case('original widened-role forgery rejected', lambda: mutated('artifact.json', widen, 'Committed allowed processes differ'))
            case('original self-rehashed classmap forgery rejected before generated PHP inspect', lambda: mutated('vendor/composer/autoload_classmap.php', forge, 'Fresh Composer generated bytes differ'))
        assert a.file_inventory(TREE) == baseline
        case('private subject source-gate no-recursion and scratch restoration', lambda: {'source_gate_calls': receipt['source_gate_calls_during_private_subject'], 'inventory_identical': True})

    # Synthetic schema1 pipeline only; no accepted owner artifact or boot claim.
    SYN = OWN / 'synthetic-closure'
    sources = {'valid.php': '<?php class PostApplySynthetic {} true;\n', 'vendor/autoload.php': '<?php null;\n',
               'vendor/composer/autoload_classmap.php': "<?php return ['PostApplySynthetic'=>__DIR__.'/../../valid.php'];\n",
               'vendor/composer/autoload_psr4.php': '<?php return [];\n',
               'vendor/composer/autoload_namespaces.php': '<?php return [];\n',
               'vendor/composer/installed.php': "<?php return ['versions'=>['edufy/runtime-owner'=>[]]];\n"}
    for name, data in sources.items():
        p = SYN / name; p.parent.mkdir(parents=True, exist_ok=True); p.write_text(data)
    a.write_json(SYN / 'composer.lock', {'packages': [], 'packages-dev': []})
    a.write_json(SYN / 'vendor/composer/installed.json', {'dev': False, 'dev-package-names': [], 'packages': []})
    composition = {'profiles': {'owner': {'modules': ['Owner'], 'processes': {'http': {'records': [], 'providers': [], 'aliases': {}}}}}, 'records': {}, 'capabilities': {}}
    coverage = c.scan(SYN, php='target')
    edges = []
    for site_id, site in coverage['sites'].items():
        assert site['resolved_target'] in {'true', 'null'}
        edges.append({'id': site_id, 'runtime': 'owner', 'source': {'path': site['path'], 'sha256': coverage['php_files'][site['path']]['sha256']}, 'target': site['resolved_target'], 'load_stage': 'active_resolution'})
        coverage['classifications'][site_id] = {'load_stage': 'active_resolution', 'resolution': 'internal', 'edge_id': site_id}
    source_files = [{'path': 'valid.php', 'kind': 'owner', 'owner': 'owner', 'sha256': a.digest((SYN / 'valid.php').read_bytes())}]
    source = {'modules': ['Owner'], 'source_files': source_files, 'source_edges': edges, 'source_edges_status': 'accepted'}
    a.write_json(SYN / 'runtime/composition.json', composition)
    a.write_json(SYN / 'runtime/packages.json', {'packages': {}})
    a.write_json(SYN / 'runtime/contracts.json', {'contracts': []})
    a.write_json(SYN / 'runtime/source-coverage.json', coverage)
    source['source_edges_coverage'] = {'path': 'runtime/source-coverage.json', 'sha256': a.digest((SYN / 'runtime/source-coverage.json').read_bytes())}
    a.write_json(SYN / 'runtime/source.json', source)
    inv = a.file_inventory(SYN)
    sr = {'schema_version': 1, 'source_gate_state': 'accepted', 'runtime': 'owner', 'files': inv,
          'composition_path': 'runtime/composition.json', 'composition_sha256': inv['runtime/composition.json'],
          'process_composition_sha256': {'http': a.digest(a.canonical({'process': composition['profiles']['owner']['processes']['http'], 'records': {}}))},
          'packages_sha256': inv['runtime/packages.json'], 'contracts_sha256': inv['runtime/contracts.json'],
          'projected_lock_sha256': inv['composer.lock'], 'autoload_sha256': a.digest(a.canonical({p:h for p,h in inv.items() if p == 'vendor/autoload.php' or p.startswith('vendor/composer/')})),
          'config_sha256': a.digest(a.canonical({})), 'source_sha256': a.digest(a.canonical(source_files))}
    a.write_json(SYN / 'artifact.json', sr)
    case('synthetic schema1 actual verify closes generated and owner sites', lambda: a.verify(SYN, php='target'), kind='synthetic schema1, real scanner and Composer inspection')
    syn_baseline = a.file_inventory(SYN)
    # Typed gate really rejects before the post-gate edge loop.
    source['source_edges'].append(dict(edges[0], id='unclassified-postapply-edge'))
    a.write_json(SYN / 'runtime/source.json', source)
    sr['files']['runtime/source.json'] = a.digest((SYN / 'runtime/source.json').read_bytes())
    a.write_json(SYN / 'artifact.json', sr)
    case('synthetic extra edge rejected by real typed gate', lambda: reject(lambda: a.verify(SYN, php='target'), 'Exact classified edge inventory'), kind='synthetic schema1, real typed gate')
    source['source_edges'].pop(); a.write_json(SYN / 'runtime/source.json', source)
    sr['files']['runtime/source.json'] = a.digest((SYN / 'runtime/source.json').read_bytes()); a.write_json(SYN / 'artifact.json', sr)
    assert a.file_inventory(SYN) == syn_baseline
    # Actual promotion entry and closure failure; no stub.
    case('promotion refuses already accepted schema before tooling', lambda: reject(lambda: a.promote(SYN, SYN / 'runtime/source-coverage.json', None), 'Candidate schema required'), kind='synthetic schema1, real promotion')
    sr['schema_version'] = 0; sr['source_gate_state'] = 'quarantined'; a.write_json(SYN / 'artifact.json', sr)
    bad = OWN / 'bad-coverage.json'; bad.write_text('{')
    case('promotion invalid coverage JSON leaves schema0', lambda: reject(lambda: a.promote(SYN, bad, None), 'Expecting property name'), kind='synthetic schema0, real promotion and inspection')
    empty = OWN / 'empty-coverage.json'; a.write_json(empty, {})
    case('promotion real closure refusal leaves quarantined schema0', lambda: reject(lambda: a.promote(SYN, empty, None), 'coverage'), kind='synthetic schema0, real closure gate')
    assert a.read_json(SYN / 'artifact.json')['schema_version'] == 0
    assert a.read_json(SYN / 'artifact.json')['source_gate_state'] == 'quarantined'
    assert not (SYN / '.promotion-receipt').exists()
    case('failed promotion remains unavailable to ordinary verify', lambda: reject(lambda: a.verify(SYN), 'Quarantined candidate'))

    # Only isolate unchanged verifier-tail order here, never a positive proof.
    iso = OWN / 'tail-order'; iso.mkdir()
    (iso / 'artifact.json').write_text('{}')
    (iso / 'coverage.json').write_text('{}')
    ih = a.digest((iso / 'coverage.json').read_bytes())
    inventory = {'coverage.json': ih, 'input.php': 'abc'}
    ir = {'runtime': 'owner'}
    isp = {'source_edges_coverage': {'path': 'coverage.json', 'sha256': ih}, 'source_edges': [{'id': 'edge', 'source': {'path': 'absent.php', 'sha256': 'bad'}, 'load_stage': 'active_resolution'}]}
    order = []
    class Gate:
        def verify_staged_gate(self, *args, **kw): order.append('typed_gate')
    def integrity(*args, **kw):
        order.append('integrity'); return ir, inventory, {'records': {}}, isp, {}, {'classmap': {}}
    with patch.object(a, '_verify_build_integrity', integrity), patch.object(a, 'source_coverage_api', lambda: Gate()):
        case('unchanged tail typed gate precedes edge provenance rejection', lambda: reject(lambda: a.verify(iso), 'Unknown staged source edge input'), kind='isolated failure-order only, integrity and typed-gate stubs')
        assert order == ['integrity', 'typed_gate']
        isp['source_edges'][0]['source']['path'] = 'input.php'
        case('unchanged tail stale edge rejected after typed gate', lambda: reject(lambda: a.verify(iso), 'Stale dependency edge'), kind='isolated failure-order only, integrity and typed-gate stubs')
        isp['source_edges'][0]['source']['sha256'] = 'abc'; isp['source_edges'][0]['load_stage'] = 'invented'
        case('unchanged tail invalid stage rejected after typed gate', lambda: reject(lambda: a.verify(iso), 'Unknown load stage'), kind='isolated failure-order only, integrity and typed-gate stubs')
    # Verify actual typed gate cannot call the private factory recursively.
    typed = ast.parse((ROOT / 'scripts/hybrid/source-coverage.py').read_bytes())
    staged = next(n for n in typed.body if isinstance(n, ast.FunctionDef) and n.name == 'verify_staged_gate')
    assert not any(isinstance(n, ast.Name) and n.id in {'verified_build_subject', 'assert_current_build_subject', 'verify', '_verify_build_integrity'} for n in ast.walk(staged))
    case('actual source-gate entry has no integrity/factory recursion', lambda: {'verified_staged_gate_AST': True}, kind='actual source static control-flow evidence')
finally:
    subprocess.run = real_run
    # Receipts are copied; only lease-owned exact target IDs are inspected.
    for inv in sorted((OWN / 'tooling').glob('invocation-*')):
        if not (inv / 'execution.json').exists(): continue
        ex = a.read_json(inv / 'execution.json'); clean = a.read_json(inv / 'cleanup.json')
        before = a.read_json(inv / 'before-inspect.json')[0]
        after = a.read_json(inv / 'after-inspect.json')[0]
        assert ex['pre_start_validated'] and clean['absent'] and clean['compose_down_exit'] == 0
        assert before['State']['Status'] == 'created' and after['State']['Status'] == 'exited'
        assert before['HostConfig']['NetworkMode'] == 'none' and before['HostConfig']['ReadonlyRootfs'] and not before['HostConfig']['PortBindings']
        assert before['Config']['Healthcheck']['Test'] == ['NONE']
        assert not any(v.startswith(('DB_', 'DATABASE_', 'COMPOSER_AUTH=', 'AWS_', 'GITHUB_TOKEN=')) for v in before['Config']['Env'])
        assert before['Config'] == after['Config'] and before['Mounts'] == after['Mounts']
        assert all(not m['RW'] or Path(m['Source']).is_relative_to(OWN) for m in before['Mounts'])
        gone = real_run(['docker', 'inspect', ex['container']], text=True, capture_output=True)
        assert gone.returncode != 0 and ('no such object: ' + ex['container']) in gone.stderr.lower()
        receipt['targets'].append({'container': ex['container'], 'exit': ex['exit'], 'exact_absence_exit': gone.returncode, 'cleanup_verified': True, 'pre_start_controls': True, 'invocation': inv.name})
        shutil.copytree(inv, OUT / 'target-receipts' / inv.name)
    assert a.digest(SOURCE.read_bytes()) == EXPECTED
    receipt['source_after_sha256'] = EXPECTED
    receipt['owned_replay_empty'] = not list((OWN / 'replays').glob('replay-*'))
    receipt['historical_copy_restored_before_cleanup'] = a.file_inventory(TREE) == baseline
    receipt['scratch_inventory_before_removal_sha256'] = a.digest(a.canonical(a.file_inventory(OWN)))
    shutil.rmtree(OWN)
    receipt['owned_scratch_absent'] = not OWN.exists()
    save()
receipt['status'] = 'PASS'
save()
print(json.dumps({'status': 'PASS', 'cases': len(receipt['cases']), 'actual_target_calls': len(receipt['targets']), 'source_sha256': EXPECTED}))

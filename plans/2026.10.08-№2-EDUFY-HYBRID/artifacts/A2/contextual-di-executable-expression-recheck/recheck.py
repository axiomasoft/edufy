#!/usr/bin/env python3
"""Independent finite scanner/consumer review; PHP fixtures remain inert inputs."""
import difflib
import importlib.util
import json
import shutil
import subprocess
import sys
from pathlib import Path

sys.dont_write_bytecode = True
ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
AUTHOR = PLAN / 'artifacts/A2/contextual-di-executable-expression-fix'
OLD = PLAN / 'artifacts/A2/contextual-di-source-correctness-recheck'
SCRATCH = ROOT / 'storage/hybrid/contextual-di-executable-expression-peer-20261009-c9ef'
SCRATCH.mkdir(parents=True, exist_ok=False)
sys.path.insert(0, str(ROOT / 'scripts/hybrid'))
import artifacts as a
spec = importlib.util.spec_from_file_location('independent_expression_coverage', ROOT / 'scripts/hybrid/source-coverage.py')
c = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = c
spec.loader.exec_module(c)
di = c.source_di

def write(name, obj):
    (OUT / name).write_text(json.dumps(obj, indent=2, ensure_ascii=False) + '\n')

author = json.loads((AUTHOR / 'terminal-result.json').read_bytes())
frozen = {
    PLAN / 'execution/A2-contextual-di-source-correctness-recheck.md': '1be835b14e2533297c8d071c2359790739164bfefcc1e1c10f536aa33b11397c',
    OLD / 'terminal-result.json': '869c9b28a1c58aac6e5a9f708a9c9f57e7553108d1824001f554ca6c4f6199b8',
    PLAN / 'execution/A2-contextual-di-executable-expression-fix.md': '836596fc6f12cf7a68e57a09f25f6e4e0ed24ad1be7f7a2f45653dc66d3c9265',
    AUTHOR / 'terminal-result.json': '8be06cb7b28aa22ff8360032469485e0d1c53bf68d977db4961aa797557f9f8e',
    AUTHOR / 'evidence-index.json': '3bf20569d0caf1b0d4a88c63fef579a4cce9d485a1a3ec134c5ea7de8950f504',
}
assert all(a.digest(p.read_bytes()) == h for p, h in frozen.items())
index = json.loads((AUTHOR / 'evidence-index.json').read_bytes())['files']
assert len(index) == 276 and all(a.digest((ROOT / p).read_bytes()) == h for p, h in index.items())
paths = set(author['source_hashes']) | set(di._GUARD_SOURCE_HASHES) | set(di.FIELD_METADATA.values()) | {
    di.RECIPE_PATH, 'scripts/hybrid/source-symbols.php', 'scripts/hybrid/artifacts.py',
    'scripts/hybrid/source-di.schema.json', 'scripts/hybrid/runtime-di-bindings.schema.json',
    'scripts/hybrid/composition.schema.json', 'scripts/hybrid/source-coverage.schema.json',
    'scripts/hybrid/source-coverage.py', 'scripts/hybrid/composition.py', 'composer.lock',
}
before = {p: a.digest((ROOT / p).read_bytes()) for p in sorted(paths)}
assert all(before[p] == h for p, h in author['source_hashes'].items())
assert before['scripts/hybrid/artifacts.py'] == '50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431'
write('inputs-before.json', before)
write('frozen-evidence-verification.json', {'hashes': {str(p.relative_to(ROOT)): h for p, h in frozen.items()}, 'author_index_files_verified': len(index), 'root_readback': json.loads((PLAN / 'artifacts/A2/sixth-batch/root-expression-repair-author-readback.json').read_bytes())})
lease = json.loads((PLAN / 'execution/A2-contextual-di-executable-expression-source-lease.json').read_bytes())
for p, h in lease['paths'].items():
    snapshot = AUTHOR / 'before' / (p + '.snapshot')
    assert a.digest(snapshot.read_bytes()) == h
    (OUT / (Path(p).name + '.reviewed.diff')).write_text(''.join(difflib.unified_diff(snapshot.read_text().splitlines(True), (ROOT / p).read_text().splitlines(True), fromfile=p + '.before', tofile=p)))

invocations = []
results = []
contexts = []
def command(argv):
    r = subprocess.run(argv, capture_output=True, text=True, cwd=ROOT)
    row = {'argv': argv, 'exit': r.returncode, 'stdout': r.stdout, 'stderr': r.stderr}
    return r, row

def observe(label, fn, expected='pass', contains=None):
    try:
        value = fn(); outcome = 'pass'
    except ValueError as e:
        value = {'error': str(e)}; outcome = 'denied'
    row = {'case': label, 'expected': expected, 'outcome': outcome, 'result': value, 'met': outcome == expected and (contains is None or contains in str(value))}
    results.append(row); write('results.json', results)
    assert row['met'], row
    return value

def target(argv, writable_root, *args, **kwargs):
    requests = [Path(v) for v in argv if isinstance(v, str) and v.endswith('/request.json') and Path(v).is_relative_to(writable_root)]
    kwargs['readonly_inputs'] = [*kwargs.get('readonly_inputs', []), *requests]
    r = a.target_php(argv, writable_root, *args, **kwargs)
    invocation = Path(r.args[r.args.index('-f') + 1]).parent
    dest = OUT / 'target-invocations' / invocation.name
    shutil.copytree(invocation, dest)
    pre = json.loads((dest / 'before-inspect.json').read_bytes())[0]
    cleanup = json.loads((dest / 'cleanup.json').read_bytes())
    assert pre['HostConfig']['ReadonlyRootfs'] and pre['HostConfig']['NetworkMode'] == 'none' and not pre['HostConfig']['PortBindings']
    assert all(not m['RW'] for m in pre['Mounts'] if m['Destination'] == '/app' or m['Source'] in [str(p) for p in requests])
    assert cleanup['absent'] and cleanup['compose_down_exit'] == 0
    invocations.append({'path': str(dest.relative_to(ROOT)), 'php_argv': argv, 'exit': r.returncode, 'cleanup': cleanup})
    write('invocations.json', invocations)
    return r
c.target_php = target

version = SCRATCH / 'version'; version.mkdir()
r = target(['-r', "echo json_encode(['php'=>PHP_VERSION,'sapi'=>PHP_SAPI,'product_loaded'=>class_exists('App\\\\Runtime\\\\RuntimeApplication',false)],JSON_THROW_ON_ERROR);"], version)
assert r.returncode == 0 and json.loads(r.stdout) == {'php': '8.5.8', 'sapi': 'cli', 'product_loaded': False}
write('target-version.json', json.loads(r.stdout))

prefix = "<?php namespace IndependentExpression; class Endpoint { public static function Ready() {} private static function Secret() {} public function Instance() {} }\n"
subjects = {
    'private_logical_keys': "function numbered() { return (['1' => 'Secret', 0 => Endpoint::class])(); }\nfunction implicit() { return ([0 => Endpoint::class, 'Secret'])(); }",
    'private_nested_selectors': "function nested($flag) { return ($flag ? ([Endpoint::class,'Secret'] ?? Endpoint::Ready(...)) : 'IndependentExpression\\\\Endpoint::Ready')(); }\nfunction shorthand() { return ([Endpoint::class,'Secret'] ?: [Endpoint::class,'Ready'])(); }",
    'public_finite': "function coalesced($flag) { return (($flag ? ['1'=>'rEaDy','0'=>Endpoint::class] : 'IndependentExpression\\\\Endpoint::READY') ?? Endpoint::Ready(...))(); }\nfunction shorthand() { return ([1=>'Ready',0=>Endpoint::class] ?: ['0'=>Endpoint::class,'1'=>'Ready'])(); }\nfunction named() { return array_map(array: [], callback: [1=>'Ready',0=>Endpoint::class]); }",
    'unknown_wrappers': "function mixed($flag,$callback) { return ($flag ? [Endpoint::class,'Ready'] : ($callback ?? [Endpoint::class,'Ready']))(); }\nfunction assigned() { return ($cb = [Endpoint::class,'Secret'])(); }\nfunction matched($flag) { return (match ($flag) { true => [Endpoint::class,'Ready'], default => [Endpoint::class,'Secret'] })(); }\nfunction coerced() { ([false=>Endpoint::class,true=>'Secret'])(); ([0.0=>Endpoint::class,1.0=>'Secret'])(); ([0=>Endpoint::class,0=>'Secret'])(); }\nfunction indirect($object,$key,$cb) { ($object->callback)(); ($object[$key])(); $cb(); }",
    'ordinary_data': "function values($object) { foreach ([1=>'php',0=>'blade'] as $value) {} $aliases=['One'=>Endpoint::class,'Two'=>Endpoint::class]; $ordinary=[0=>'concrete',1=>'shared']; return ['concrete','shared'] === ['target_source','registration_source'] && 'IndependentExpression\\\\Endpoint::Secret' !== 'IndependentExpression\\\\Endpoint::Ready' && $object::class; }",
}

def scan(root, label):
    analysis, symbols, native = c._analysis(root, php='target', scratch=SCRATCH, _include_native=True)
    write(label + '-analysis.json', analysis)
    assert '/di-' + before['scripts/hybrid/source-di.php'] + '/' in analysis['scanner']['version']
    return analysis, symbols, native

def mandatory(label, root, fresh, native, selected=None, recipes=None, expected='denied', contains='DI runtime/role/canonical'):
    saved = a.canonical(fresh)
    ctx = c._mint_context(root, fresh, native, selected, 'community' if selected else None, 'console' if selected else None)
    contexts.append(ctx)
    assert ctx in di._ISSUED_CONTEXTS and ctx.analysis is fresh and ctx.analysis_sha256 == a.digest(saved)
    record = {'case': label, 'private_context_id': id(ctx), 'fresh_analysis_id': id(fresh), 'fresh_registered': id(fresh) in c._FRESH_ANALYSES, 'unchanged_analysis_sha256': a.digest(saved), 'scanner_sha256': ctx.scanner_sha256, 'native_sha256': ctx.native_sha256}
    result = observe(label, lambda: di.verify_di_admission(root, fresh, selected, recipes or {'schema_version': 1, 'recipes': []}, _context=ctx), expected, contains)
    assert a.canonical(fresh) == saved and record['fresh_registered']
    record['outcome'] = result
    existing = json.loads((OUT / 'private-mandatory-contexts.json').read_bytes()) if (OUT / 'private-mandatory-contexts.json').exists() else []
    write('private-mandatory-contexts.json', [*existing, record])

for label, body in subjects.items():
    root = SCRATCH / label; root.mkdir()
    fixture = prefix + body + "\nthrow new \\RuntimeException('This source is an inert review fixture');\n"
    (root / 'entry.php').write_text(fixture)
    (OUT / (label + '-fixture.php')).write_text(fixture)
    fresh, _, native = scan(root, label)
    rows = list(fresh['di']['members'].values())
    group = {}
    for row in rows:
        group.setdefault(row['enclosing_symbol'].split('\\')[-1], []).append(row)
    write(label + '-members-by-function.json', group)
    if label == 'private_logical_keys':
        assert set(group) == {'numbered', 'implicit'} and all(len(v) == 1 and v[0]['member'] == 'Secret' and v[0]['dispatch'] == 'static_callable' for v in group.values())
    elif label == 'private_nested_selectors':
        assert len(group['nested']) == 3 and len(group['shorthand']) == 2 and all(x['dispatch'] == 'static_callable' for x in rows)
    elif label == 'public_finite':
        assert len(group['coalesced']) == 3 and len(group['shorthand']) == 2 and len(group['named']) == 1
        assert all(x['dispatch'] == 'static_callable' for x in rows)
        for i, row in enumerate(rows):
            observe('public_exact_declaration_' + str(i), lambda row=row: di._verify_static_callable(root, fresh, row))
    elif label == 'unknown_wrappers':
        assert {x['dispatch'] for x in group['mixed']} == {'static_callable', 'dynamic_static'} and len(group['mixed']) == 3
        for name, count in [('assigned', 1), ('matched', 1), ('coerced', 3), ('indirect', 3)]:
            assert sum(x['dispatch'] == 'dynamic_static' for x in group[name]) == count, (name, group[name])
    else:
        assert rows == []
    if label.startswith('private_'):
        for i, row in enumerate(rows):
            if row['member'] == 'Secret':
                observe(label + '_private_declaration_' + str(i), lambda row=row: di._verify_static_callable(root, fresh, row), 'denied', 'exact public static declaration')
    mandatory('mandatory_' + label, root, fresh, native, expected='pass' if label == 'ordinary_data' else 'denied', contains='di_source_verified' if label == 'ordinary_data' else 'DI runtime/role/canonical')

stage = SCRATCH / 'technical-stage'; stage.mkdir()
recipes = json.loads((ROOT / di.RECIPE_PATH).read_bytes())
base = set(di._GUARD_SOURCE_HASHES) | set(di.FIELD_METADATA.values()) | {row['source']['path'] for row in recipes['recipes']} | {di.RECIPE_PATH}
for p in sorted(base):
    dest = stage / p; dest.parent.mkdir(parents=True, exist_ok=True); shutil.copyfile(ROOT / p, dest)
fresh, _, native = scan(stage, 'technical-stage')
observe('eighteen_recipes_two_replacements', lambda: {'recipes': len(di.validate_recipes(recipes, fresh)['recipes']), 'replacements': sum(x['replaces'] is not None for x in recipes['recipes'])})
assert len(recipes['recipes']) == 18 and sum(x['replaces'] is not None for x in recipes['recipes']) == 2
bridges = []
for bridge in fresh['di']['guard_bridges'].values():
    callee = bridge['callee']; body = (stage / callee['path']).read_bytes()[slice(*callee['byte_span'])]
    if callee['symbol'].lower().endswith('::call'):
        observe('authentic_controlled_call_bridge', lambda bridge=bridge: di._verify_guards(stage, fresh['di'], bridge))
    else:
        assert body == b'$this->build($concrete)'
    bridges.append({'descriptor': bridge, 'callee_bytes': body.decode()})
assert len(bridges) == 2; write('controlled-bridges.json', bridges)
remaining = [dict(row, source_bytes=(stage / row['path']).read_bytes()[slice(*row['call_span'])].decode()) for row in fresh['di']['members'].values() if row['dispatch'] in {'dynamic_static', 'static_callable'}]
assert len(remaining) == 26
old = json.loads((OLD / 'remaining-eleven.json').read_bytes())
assert len(old) == 11 and all(row in remaining for row in old)
author_stage = json.loads((AUTHOR / 'final-technical-stage-analysis.json').read_bytes())
assert fresh['di'] == author_stage['di']
write('technical-stage-protected-expressions.json', remaining)
write('technical-stage-equivalence.json', {'same_di_as_frozen_final_author': True, 'total': len(remaining), 'old_eleven_retained': True, 'added_execution_rows': len(remaining) - len(old)})
audit = stage / di.AUDIT_PATH; audit.parent.mkdir(parents=True, exist_ok=True); audit.write_bytes(di.audit_bytes(fresh['di']))
selected, _ = c._canonical_selection(fresh, 'community', 'console', root=stage)
mandatory('genuine_technical_stage_RED', stage, fresh, native, selected, recipes, contains='Unresolved dynamic static DI dispatch unavailable')

data = []
for row in json.loads((AUTHOR / 'actual-data-spans.json').read_bytes()):
    span = row['span']; body = (stage / row['path']).read_bytes()
    assert a.digest(body) == row['sha256'] and body[slice(*span)].decode() == row['bytes']
    assert not any(m['path'] == row['path'] and m['call_span'] == span for m in fresh['di']['members'].values())
    data.append(row)
assert len(data) >= 5; write('authentic-data-span-controls.json', data)
(stage / 'independent-raw.php').write_text("<?php function caseEntry($app) { return \\iLLuminate\\Container\\bOUNDmETHOD::CaLl($app, 'strlen'); } function lowerEntry($app) { return \\Illuminate\\Container\\BoundMethod::call($app, 'strlen'); } function upperEntry($app) { return \\Illuminate\\Container\\BoundMethod::CALL($app, 'strlen'); }")
raw, _, raw_native = scan(stage, 'raw-case-control')
rawrows = [x for x in raw['di']['members'].values() if x['path'] == 'independent-raw.php']
assert {x['member'] for x in rawrows} == {'CaLl', 'call', 'CALL'} and all(x['static_class'].lower() == 'illuminate\\container\\boundmethod' for x in rawrows)
write('raw-case-rows.json', rawrows)
audit.write_bytes(di.audit_bytes(raw['di']))
raw_selected, _ = c._canonical_selection(raw, 'community', 'console', root=stage)
mandatory('actual_raw_mixed_case_guard', stage, raw, raw_native, raw_selected, recipes, contains='Raw BoundMethod::call unavailable')

after = {p: a.digest((ROOT / p).read_bytes()) for p in before}
write('inputs-after.json', after); assert before == after
assert all(a.digest(p.read_bytes()) == h for p, h in frozen.items())
r, git_symbols = command(['git', 'show', 'HEAD:scripts/hybrid/source-symbols.php'])
assert r.returncode == 0 and r.stdout.encode() == (ROOT / 'scripts/hybrid/source-symbols.php').read_bytes()
ids = [r['cleanup']['container'] for r in invocations]
r, absence = command(['docker', 'inspect', *ids]); write('exact-owned-cleanup-absence.json', absence)
assert r.returncode == 1 and json.loads(r.stdout) == [] and all(cid in r.stderr for cid in ids)
assert len(contexts) == len({id(ctx) for ctx in contexts}) and all(x['exit'] == 0 for x in invocations)
write('check-result.json', {'status': 'BOUNDED_PASS', 'cases': len(results), 'all_expected_results_met': all(x['met'] for x in results), 'target_invocations': len(invocations), 'private_mandatory_calls': len(contexts), 'technical_stage': 'RED_Unresolved_dynamic_static_DI_dispatch_unavailable', 'expression_rows': 26, 'old_eleven_retained': True, 'all_exact_owned_ids_absent': True, 'owned_ids': ids, 'protected_inputs_unchanged': True, 'source_symbols_v1_equal_HEAD': True, 'current_source_hashes': author['source_hashes'], 'whole_source_native_projection_boot_A2_accepted': False})
print(json.dumps({'status': 'BOUNDED_PASS', 'cases': len(results), 'invocations': len(invocations), 'technical_stage': 'RED', 'expressions': 26}))

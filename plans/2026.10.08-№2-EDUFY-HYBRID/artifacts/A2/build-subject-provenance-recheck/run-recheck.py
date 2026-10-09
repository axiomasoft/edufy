#!/usr/bin/env python3
"""Independent held-patch recheck; exact source is compiled in memory only."""
import ast
import copy
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import types
sys.dont_write_bytecode = True
ROOT = Path('/home/vostrikov/projects/edufy')
OUT = Path(__file__).resolve().parent
OWN = ROOT / 'storage/hybrid/build-subject-provenance-recheck'
AUTHOR = OUT.parent / 'build-subject-provenance-correction'
assert Path.cwd() == ROOT
assert subprocess.check_output(['git', 'rev-parse', '--show-toplevel'], text=True).strip() == str(ROOT)
assert subprocess.check_output(['git', 'check-ignore', str(OWN)], text=True).strip()
sha = lambda b: hashlib.sha256(b).hexdigest()
base = (ROOT / 'scripts/hybrid/artifacts.py').read_text()
patch = (AUTHOR / 'artifacts.py.proposed.v2.patch').read_text()
assert sha(base.encode()) == 'd109365cbe449ff4fe25152e728af1398211a5c725a2d3e0fd28d64bea4b84f1'
assert sha(patch.encode()) == '36412ba02e9fe7a635744d3f91a86e79913652ea93f2fc4959f9841aa60c12e9'
# Independently apply unified hunks to immutable bytes, never to a file.
lines = base.splitlines(keepends=True)
result = []
cursor = 0
hunks = patch.splitlines(keepends=True)
i = 2
while i < len(hunks):
    m = re.fullmatch(r'@@ -(\d+),(\d+) \+(\d+),(\d+) @@\n', hunks[i])
    assert m, hunks[i]
    start = int(m[1]) - 1
    result.extend(lines[cursor:start]); cursor = start; i += 1
    old_count = new_count = 0
    while i < len(hunks) and not hunks[i].startswith('@@'):
        line = hunks[i]; i += 1
        if line[0] in ' -':
            assert lines[cursor] == line[1:]
            cursor += 1; old_count += 1
        if line[0] in ' +':
            result.append(line[1:]); new_count += 1
    assert old_count == int(m[2]) and new_count == int(m[4])
result.extend(lines[cursor:])
held = ''.join(result)
assert sha(held.encode()) == 'e8ee0a0db5a75e4dc505f17c441e607157408a437207f0ff720f7edda98e4e07'
ns = {'__name__': 'independent_held_recheck', '__file__': str(ROOT / 'scripts/hybrid/artifacts.py')}
exec(compile(held, '<independent-exact-held-patch>', 'exec'), ns)
# Only receipt and replay destinations are redirected to the reviewer lease.
fn = held[held.index('def target_php('):held.index('\n\ndef unpack_package(')]
assert fn.count("storage/hybrid/a2-tooling") == 1
exec(compile(fn.replace('storage/hybrid/a2-tooling', 'storage/hybrid/build-subject-provenance-recheck/tooling'), '<own-receipt-routing>', 'exec'), ns)
ns['_BUILD_REPLAY_ROOT'] = str(OWN / 'replays')
a = types.SimpleNamespace(**ns)
OWN.mkdir(parents=True, exist_ok=True)
receipt = {'schema_version': 1, 'cwd': str(ROOT), 'git_root': str(ROOT), 'head': subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip(),
    'common_sha256': sha(base.encode()), 'patch_sha256': sha(patch.encode()), 'held_module_sha256': sha(held.encode()), 'cases': [], 'commands': [], 'targets': []}
def save():
    a.write_json(OUT / 'review-receipt.json', receipt)
def case(name, fn):
    detail = fn()
    receipt['cases'].append({'name': name, 'passed': True, 'detail': detail})
    print('PASS', name, flush=True); save()
def reject(fn, expected=None):
    try: fn()
    except (ValueError, TypeError) as error:
        assert expected is None or expected in str(error), str(error)
        return {'reason': str(error)}
    raise AssertionError('Unexpected acceptance')

def evidence():
    index = json.loads((AUTHOR / 'evidence-index.json').read_bytes())
    assert len(index['files']) == 231
    for path, expected in index['files'].items():
        assert (ROOT / path).is_relative_to(AUTHOR)
        assert sha((ROOT / path).read_bytes()) == expected, path
    terminal = json.loads((AUTHOR / 'terminal-result.json').read_bytes())
    for key, name in [('evidence_index_sha256', 'evidence-index.json'), ('probe_receipt_sha256', 'probe-receipt.json')]:
        assert terminal[key] == sha((AUTHOR / name).read_bytes())
    assert terminal['report_sha256'] == sha((ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID/execution/A2-build-subject-provenance-correction.md').read_bytes())
    probes = json.loads((AUTHOR / 'probe-receipt.json').read_bytes())
    assert len(probes['cases']) == 37 and all(c['passed'] for c in probes['cases'])
    assert len(probes['target_controls']) == 34
    for c in probes['target_controls']:
        assert c['cleanup_verified'] and c['process_exit'] == 0
        saved = AUTHOR / 'target-receipts' / Path(c['invocation']).name
        rendered = json.loads((saved / 'rendered-config.json').read_bytes())['services']['tooling']
        before = json.loads((saved / 'before-inspect.json').read_bytes())[0]
        after = json.loads((saved / 'after-inspect.json').read_bytes())[0]
        assert before['Config']['Healthcheck']['Test'] == ['NONE']
        assert before['HostConfig']['NetworkMode'] == 'none' and not before['HostConfig']['PortBindings']
        assert before['State']['Status'] == 'created' and after['State']['ExitCode'] == 0
        want = {m['target']: (m['source'], not bool(m.get('read_only'))) for m in rendered['volumes']}
        got = {m['Destination']: (m['Source'], m['RW']) for m in before['Mounts'] if m['Type'] == 'bind'}
        assert want == got
    extra = json.loads((AUTHOR / 'extra-api-probes.json').read_bytes())
    assert len(extra['cases']) == 6 and extra['target_calls'] == 0
    return {'verified_evidence_hashes': 231, 'author_cases': 37, 'author_extra_API_cases': 6, 'author_actual_invocations': 34}
case('independent evidence hashes and actual control readback', evidence)

def structure():
    old = ast.parse(base); new = ast.parse(held)
    funcs = lambda tree: {n.name: n for n in tree.body if isinstance(n, ast.FunctionDef)}
    oldf, newf = funcs(old), funcs(new)
    names = ['prepare', 'promote', 'source_coverage_api', 'build_projection', 'selected_composition', 'invoke_projection', 'target_projection', 'unpack_package']
    for name in names:
        assert ast.dump(oldf[name], include_attributes=False) == ast.dump(newf[name], include_attributes=False)
    oldtail = oldf['verify'].body[next(i for i, n in enumerate(oldf['verify'].body) if isinstance(n, ast.If) and '_closure' in ast.unparse(n.test)):]
    assert [ast.dump(n) for n in oldtail] == [ast.dump(n) for n in newf['verify'].body[1:]]
    factory = ast.unparse(newf['verified_build_subject'])
    assert "generated(inventory) == fresh_generated" in factory
    assert factory.index("generated(inventory) == fresh_generated") < factory.index("_replay_projection('inspect'")
    assert 'invoke_projection(' not in factory and 'source_coverage_api(' not in factory
    return {'unchanged_functions': names, 'closure_edge_promotion_tail_preserved': True, 'raw_comparison_precedes_trusted_inspection': True}
case('independent AST control-flow preservation and raw-before-inspect ordering', structure)

real_run = subprocess.run
active = None
def controlled_run(argv, **kw):
    global active
    if not isinstance(argv, list) or argv[0] != 'docker': return real_run(argv, **kw)
    entry = {'argv': argv}
    receipt['commands'].append(entry)
    if 'compose' in argv and 'up' in argv:
        prefix = argv[:argv.index('up')]
        made = real_run(prefix + ['create'], **dict(kw, check=False))
        receipt['commands'].append({'argv': prefix + ['create'], 'exit': made.returncode})
        assert made.returncode == 0, made.stderr
        active = real_run(prefix + ['ps', '-a', '-q', 'tooling'], **dict(kw, check=True)).stdout.strip()
        assert re.fullmatch('[a-f0-9]{12,64}', active)
        inspection = real_run(['docker', 'inspect', active], text=True, capture_output=True, check=True)
        before = json.loads(inspection.stdout)[0]
        invocation = Path(argv[argv.index('-f', argv.index('-f') + 1) + 1]).parent
        rendered = real_run(prefix + ['config', '--format', 'json'], **dict(kw, check=True))
        (invocation / 'before-inspect.json').write_text(inspection.stdout)
        (invocation / 'rendered-config.json').write_text(rendered.stdout)
        service = json.loads(rendered.stdout)['services']['tooling']
        hc, config = before['HostConfig'], before['Config']
        assert before['Image'] == 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
        assert config['Entrypoint'] == ['php'] and config['Healthcheck']['Test'] == ['NONE']
        assert before['State']['Status'] == 'created'
        assert hc['NetworkMode'] == 'none' and hc['ReadonlyRootfs'] and not hc.get('PortBindings')
        assert not hc['Privileged'] and not hc.get('Devices') and not hc.get('CapAdd')
        assert not any(v.startswith(('DB_', 'DATABASE_', 'COMPOSER_AUTH=', 'AWS_', 'GITHUB_TOKEN=')) for v in config['Env'])
        wanted = {m['target']: (m['source'], not bool(m.get('read_only'))) for m in service['volumes']}
        actual = {m['Destination']: (m['Source'], m['RW']) for m in before['Mounts'] if m['Type'] == 'bind'}
        assert actual == wanted and actual['/app'] == (str(ROOT), False)
        assert all(not rw or Path(path).is_relative_to(OWN) for path, rw in actual.values())
        receipt['targets'].append({'container': active, 'invocation': str(invocation.relative_to(ROOT)), 'pre_start_controls': True,
            'network': 'none', 'published_ports': [], 'DB_environment': False, 'healthcheck': ['NONE'], 'actual_mounts_equal_rendered': True})
    result = real_run(argv, **kw)
    entry['exit'] = result.returncode
    entry['stdout_sha256'] = sha((result.stdout or '').encode()); entry['stderr_sha256'] = sha((result.stderr or '').encode())
    if 'compose' in argv and 'up' in argv:
        inspected = real_run(['docker', 'inspect', active], text=True, capture_output=True, check=True)
        (invocation / 'after-inspect.json').write_text(inspected.stdout)
        after = json.loads(inspected.stdout)[0]
        assert after['Config'] == before['Config'] and after['Mounts'] == before['Mounts']
        for k in ['NetworkMode', 'ReadonlyRootfs', 'PortBindings', 'Privileged', 'CapAdd', 'Devices', 'Binds']:
            assert after['HostConfig'].get(k) == before['HostConfig'].get(k)
        receipt['targets'][-1]['process_exit'] = after['State']['ExitCode']
    if 'compose' in argv and 'down' in argv:
        assert result.returncode == 0
        gone = real_run(['docker', 'inspect', active], text=True, capture_output=True)
        assert gone.returncode != 0
        receipt['commands'].append({'argv': ['docker', 'inspect', active], 'exit': gone.returncode, 'purpose': 'exact cleanup absence'})
        receipt['targets'][-1]['cleanup_verified'] = True
    return result

TREE = OWN / 'historical-candidate'
assert not TREE.exists(), 'Reviewer scratch must be new'
shutil.copytree(ROOT / 'storage/hybrid/primary-launch-implementation/learning-cold', TREE)
baseline = a.file_inventory(TREE)
closure_calls = []
def no_closure():
    closure_calls.append(True)
    raise AssertionError('Source closure recursion')
ns['source_coverage_api'] = no_closure
def mutate(path, edit, expected):
    target = TREE / path
    before = target.read_bytes(); original_receipt = (TREE / 'artifact.json').read_bytes()
    start = len(receipt['targets'])
    try:
        edit(target)
        if path != 'artifact.json':
            value = json.loads(original_receipt)
            inv = a.file_inventory(TREE); inv.pop('artifact.json')
            value['files'] = inv
            value['autoload_sha256'] = a.digest(a.canonical({p: h for p, h in inv.items() if p == 'vendor/autoload.php' or p.startswith('vendor/composer/')}))
            for key, p in [('projected_lock_sha256', 'composer.lock'), ('packages_sha256', 'runtime/packages.json')]: value[key] = inv[p]
            a.write_json(TREE / 'artifact.json', value)
        detail = reject(lambda: ns['verified_build_subject'](TREE), expected)
        detail['fresh_target_invocations'] = len(receipt['targets']) - start
        return detail
    finally:
        target.write_bytes(before); (TREE / 'artifact.json').write_bytes(original_receipt)
def json_edit(key, value):
    def edit(p):
        item = a.read_json(p); item[key] = value; a.write_json(p, item)
    return edit

try:
    subprocess.run = controlled_run
    subject = ns['verified_build_subject'](TREE)
    case('fresh authentic historical candidate replay', lambda: {'data': json.loads(subject['data']), 'roles': json.loads(subject['allowed_processes']), 'classmap_entries': len(json.loads(subject['classmap']))})
    for name, roles in [('original PL-H1 widened roles', ['http', 'console', 'unreviewed']), ('duplicate roles', ['http', 'console', 'http']), ('removed role', ['console']), ('role wrong type', 'http'), ('reordered roles', ['console', 'http'])]:
        case(name, lambda roles=roles: mutate('artifact.json', json_edit('allowed_processes', roles), 'Committed allowed processes differ'))
    case('original PL-H1 forged classmap with receipt self-rehash', lambda: mutate('vendor/composer/autoload_classmap.php', lambda p: p.write_bytes(p.read_bytes().replace(b'return array(', b"return array(\n 'ReviewForgedClass' => $baseDir . '/bootstrap/runtime.php',", 1)), 'Fresh Composer generated bytes differ'))
    case('forged root loader payload rejects without candidate PHP effect', lambda: mutate('vendor/autoload.php', lambda p: p.write_bytes(p.read_bytes().replace(b'<?php', b"<?php\nfile_put_contents(__DIR__ . '/review-executed', 'BAD');", 1)), 'Fresh Composer generated bytes differ'))
    assert not (TREE / 'vendor/review-executed').exists()
    case('forged closure edge semantics with receipt self-rehash', lambda: mutate('runtime/packages.json', json_edit('edges', []), 'Fresh Composer dependency edges differ'))
    case('forged projected root with receipt self-rehash', lambda: mutate('composer.json', json_edit('description', 'Independent forged root'), 'Fresh projected composer.json differs'))
    case('copied subject cannot confer authority', lambda: reject(lambda: ns['assert_current_build_subject'](dict(subject)), 'Foreign or stale'))
    case('caller controls cannot confer authority', lambda: reject(lambda: ns['verified_build_subject'](TREE, accepted=True)))
    case('fresh current replay redoes all three Composer operations', lambda: {'identical': ns['assert_current_build_subject'](subject)['data'] == subject['data']})
    case('schema0 remains rejected by ordinary verify', lambda: reject(lambda: ns['verify'](TREE), 'Quarantined candidate'))
    assert not closure_calls and a.file_inventory(TREE) == baseline
finally:
    subprocess.run = real_run
    receipt['source_closure_calls'] = len(closure_calls)
    save()

# Probe production rendered validation without executing an unsafe target. The
# subprocess stub raises at up, recording that unsafe configuration reached it.
class WouldExecute(RuntimeError): pass
def rendered_probe(label, change):
    attempted = []
    def fake_run(argv, **kw):
        if 'config' in argv:
            inv = Path(argv[argv.index('-f', argv.index('-f') + 1) + 1]).parent
            override = a.read_json(inv / 'compose.json')['services']['tooling']
            service = dict(override, network_mode='none', read_only=True, image='sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad', entrypoint=['php'])
            service['volumes'] = [{'type': 'bind', 'source': str(ROOT), 'target': '/app', 'read_only': True},
                {'type': 'bind', 'source': str(inv), 'target': '/app/storage/hybrid/a2-tooling'}] + service['volumes']
            change(service)
            return subprocess.CompletedProcess(argv, 0, json.dumps({'services': {'tooling': service}}), '')
        if 'up' in argv:
            attempted.append(argv)
            raise WouldExecute(label)
        if 'down' in argv: return subprocess.CompletedProcess(argv, 0, '', '')
        raise AssertionError(argv)
    subprocess.run = fake_run
    try:
        try: ns['target_php'](['--version'], TREE, readonly_inputs=[TREE / 'artisan'])
        except WouldExecute: pass
        else: raise AssertionError('Probe did not reach up')
        assert attempted
        return {'unsafe_rendered_config_reached_up': True, 'actual_execution': False, 'argv': attempted[0]}
    finally: subprocess.run = real_run
def wrong_target(service):
    next(m for m in service['volumes'] if m['source'] == str(TREE / 'artisan'))['target'] = '/app/scripts/hybrid/composer-projection.php'
for name, change in [('substituted target image', lambda s: s.update(image='unadmitted-image:latest')),
                     ('substituted PHP entrypoint', lambda s: s.update(entrypoint=['sh', '-c'])),
                     ('ambient credential environment', lambda s: s['environment'].update(COMPOSER_AUTH='credential', DATABASE_URL='forbidden')),
                     ('readonly overlay overwrites projection executable', wrong_target),
                     ('healthcheck reenabled', lambda s: s.update(healthcheck={'test': ['CMD', 'php', '-r', 'echo 1;']}))]:
    case('MATERIAL validation gap: ' + name, lambda name=name, change=change: rendered_probe(name, change))

def mount_rejections():
    cases = []
    for paths in [[ROOT], [TREE / 'artisan', TREE / 'artisan'], [TREE / 'vendor', TREE / 'vendor/brick/math'], [TREE / 'missing']]:
        cases.append(reject(lambda paths=paths: ns['target_php'](['--version'], TREE, readonly_inputs=paths)))
    link = TREE / 'symlink-probe'; link.symlink_to(TREE / 'artisan')
    try: cases.append(reject(lambda: ns['target_php'](['--version'], TREE, readonly_inputs=[link]), 'Symlink forbidden'))
    finally: link.unlink()
    return cases
case('escape duplicate overlap missing and symlink inputs reject before tooling', mount_rejections)
assert a.file_inventory(TREE) == baseline
assert not any((OWN / 'replays').iterdir())
assert all(t['cleanup_verified'] and t['process_exit'] == 0 for t in receipt['targets'])
assert sha((ROOT / 'scripts/hybrid/artifacts.py').read_bytes()) == receipt['common_sha256']
receipt.update(exit=0, decision='MAJOR_PRODUCTION_TARGET_CONTROLS_ONLY_IN_HARNESS', original_tree_unchanged=True,
    accepted_source_positives=0, accepted_owner_boots=0, accepted_LA_values=False, common_applied=False, replay_trees_removed=True,
    actual_target_invocations=len(receipt['targets']), actual_target_cleanups_verified=True)
shutil.rmtree(TREE)
target_out = OUT / 'target-receipts'; target_out.mkdir()
for target in receipt['targets']:
    source = ROOT / target['invocation']; shutil.copytree(source, target_out / source.name)
save()
print('COMPLETE', len(receipt['cases']), 'cases', len(receipt['targets']), 'genuine target invocations', flush=True)

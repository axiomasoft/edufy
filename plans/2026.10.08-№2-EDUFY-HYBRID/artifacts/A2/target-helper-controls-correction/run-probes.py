#!/usr/bin/env python3
import ast
import copy
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import types
sys.dont_write_bytecode = True
ROOT = Path('/home/vostrikov/projects/edufy')
OUT = Path(__file__).resolve().parent
OWN = ROOT / 'storage/hybrid/target-helper-controls-correction'
sys.path.insert(0, str(OUT))
import runpy
proposed_source = runpy.run_path(str(OUT / 'make-patch.py'))['proposed_source']
assert Path.cwd() == ROOT
assert subprocess.check_output(['git', 'rev-parse', '--show-toplevel'], text=True).strip() == str(ROOT)
assert subprocess.check_output(['git', 'check-ignore', str(OWN)], text=True).strip()
base, v2, held = proposed_source()
sha = lambda data: hashlib.sha256(data).hexdigest()
ns = {'__name__': 'held_v3_probes', '__file__': str(ROOT / 'scripts/hybrid/artifacts.py')}
exec(compile(held, '<held-v3>', 'exec'), ns)
start = held.index('def target_php('); end = held.index('\n\ndef unpack_package(', start)
fn = held[start:end].replace("local('storage/hybrid/a2-tooling', exists=False)", "local('storage/hybrid/target-helper-controls-correction/tooling', exists=False)")
exec(compile(fn, '<own-control-destination>', 'exec'), ns)
ns['_BUILD_REPLAY_ROOT'] = str(OWN / 'replays')
a = types.SimpleNamespace(**ns)
OWN.mkdir(parents=True, exist_ok=True)
previous_invocations = set((OWN / 'tooling').glob('invocation-*'))
real_run = subprocess.run
receipt = {'schema_version': 1, 'cwd': str(ROOT), 'git_root': str(ROOT), 'common_sha256': sha(base.encode()),
    'v2_patch_sha256': sha((OUT.parent / 'build-subject-provenance-correction/artifacts.py.proposed.v2.patch').read_bytes()),
    'v3_patch_sha256': sha((OUT / 'artifacts.py.proposed.v3.patch').read_bytes()), 'v3_module_sha256': sha(held.encode()),
    'cases': [], 'commands': [], 'actual_targets': [], 'source_closure_calls': 0}
def save(): a.write_json(OUT / 'probe-receipt.json', receipt)
def case(name, fn):
    value = fn(); receipt['cases'].append({'name': name, 'passed': True, 'detail': value}); save(); print('PASS', name, flush=True)
def reject(fn, expected=None):
    try: fn()
    except (ValueError, TypeError) as error:
        assert expected is None or expected in str(error), str(error)
        return {'reason': str(error)}
    raise AssertionError('Unexpected acceptance')
def structure():
    funcs = lambda src: {f.name: ast.dump(f, include_attributes=False) for f in ast.parse(src).body if isinstance(f, ast.FunctionDef)}
    old, new = funcs(v2), funcs(held)
    unchanged = [name for name in old if name != 'target_php']
    assert all(old[name] == new[name] for name in unchanged)
    return {'unchanged_v2_functions': unchanged, 'only_changed_function': 'target_php', 'new_control_helper': '_target_container'}
case('v2 factory raw Composer provenance and verify flow preserved', structure)
TREE = OWN / 'historical-candidate'
assert not TREE.exists(), 'Scratch must be fresh'
shutil.copytree(ROOT / 'storage/hybrid/primary-launch-implementation/learning-cold', TREE)
baseline = a.file_inventory(TREE)
fixture_path = OUT.parent / 'build-subject-provenance-recheck/target-receipts/invocation-9442106213de/before-inspect.json'
fixture = json.loads(fixture_path.read_bytes())[0]
ID = 'a' * 64
def stub_probe(label, rendered_change=None, actual_change=None, fail=None):
    commands = []; state = {'made': False, 'started': False, 'removed': False}; invocation = None
    def fake(args, **kw):
        nonlocal invocation
        commands.append(args)
        def result(code=0, out='', err=''): return subprocess.CompletedProcess(args, code, out, err)
        if 'compose' in args:
            invocation = Path(args[args.index('-f') + 1]).parent
            expected = a.read_json(invocation / 'compose.json')
            if 'config' in args:
                rendered = copy.deepcopy(expected)
                if rendered_change: rendered_change(rendered['services']['tooling'])
                return result(out=json.dumps(rendered))
            if 'ps' in args:
                if fail == 'ps' and state['made'] and not state['removed']: return result(1, err='injected ID lookup failure')
                return result(out=ID if state['made'] and not state['removed'] else '')
            if 'create' in args:
                state['made'] = True
                return result(1 if fail == 'create' else 0, err='injected create failure' if fail == 'create' else '')
            if 'down' in args:
                if fail == 'down': return result(1, err='injected down failure')
                state['removed'] = True; return result()
        if args[:3] == ['docker', 'image', 'inspect']:
            return result(out=json.dumps([{'Id': fixture['Image'], 'Config': {'Env': ['PATH=/usr/bin']}}]))
        if args[:2] == ['docker', 'inspect']:
            if fail == 'inspect' and state['made'] and not state['removed']: return result(1, err='injected inspect failure')
            if state['removed']:
                return result(1, err='Cannot connect to Docker daemon' if fail == 'absence' else 'Error: No such object: ' + ID)
            service = json.loads(json.dumps(a.read_json(invocation / 'compose.json')['services']['tooling']).replace('$$', '$'))
            value = copy.deepcopy(fixture)
            value['Id'] = ID; value['Path'] = 'php'; value['Args'] = service['command']
            cfg = value['Config']; cfg['Cmd'] = service['command']; cfg['User'] = service['user']
            cfg['Env'] = ['PATH=/usr/bin'] + [k + '=' + v for k, v in service['environment'].items()]
            cfg['Labels']['com.docker.compose.project'] = a.read_json(invocation / 'compose.json')['name']
            value['Mounts'] = [{'Type': m['type'], 'Source': m['source'], 'Destination': m['target'], 'RW': not m.get('read_only', False), 'Propagation': 'rprivate'} for m in service['volumes']]
            if state['started']: value['State'].update(Status='exited', StartedAt='2026-10-09T00:00:00Z', ExitCode=7)
            if actual_change: actual_change(value)
            return result(out=json.dumps([value]))
        if args[:2] == ['docker', 'start']:
            assert actual_change is None and rendered_change is None, 'Unsafe stub reached execution'
            if fail == 'start': return result(1, err='injected start failure')
            state['started'] = True; return result(7, out='literal tail')
        if args[:2] == ['docker', 'logs']:
            return result(1 if fail == 'logs' else 0, 'literal tail', 'injected logs failure' if fail == 'logs' else '')
        if args[:2] == ['docker', 'rm']:
            assert args[-1] == ID; state['removed'] = True; return result()
        raise AssertionError(args)
    subprocess.run = fake
    try:
        if rendered_change or actual_change or fail:
            detail = reject(lambda: ns['target_php'](['--version'], TREE, readonly_inputs=[TREE / 'artisan']))
        else:
            result = ns['target_php'](['--version'], TREE, readonly_inputs=[TREE / 'artisan'])
            assert result.returncode == 7 and result.stdout == 'literal tail'
            detail = {'returned_real_exit': 7, 'tail_preserved': True}
        assert not state['made'] or state['removed']
        if rendered_change: assert not state['made'] and not state['started']
        if actual_change: assert state['made'] and not state['started']
        detail.update(actual_execution=False, commands=commands, state=state)
        return detail
    finally: subprocess.run = real_run
def redirect(s):
    next(m for m in s['volumes'] if m['source'] == str(TREE / 'artisan'))['target'] = '/app/scripts/hybrid/composer-projection.php'
for label, mutation in [
    ('wrong image', lambda s: s.update(image='unadmitted-image:latest')),
    ('shell entrypoint', lambda s: s.update(entrypoint=['sh', '-c'])),
    ('DB credential environment', lambda s: s['environment'].update(COMPOSER_AUTH='credential', DATABASE_URL='forbidden')),
    ('RO overlay over projection executable', redirect),
    ('executable healthcheck', lambda s: s.update(healthcheck={'test': ['CMD', 'php', '-r', 'echo 1;']})),
    ('unexpected command', lambda s: s.update(command=['-r', 'exit(0);'])),
    ('privileged service option', lambda s: s.update(privileged=True)),
    ('duplicate mount', lambda s: s['volumes'].append(copy.deepcopy(s['volumes'][0])))]:
    case('rendered rejects before create: ' + label, lambda label=label, mutation=mutation: stub_probe(label, rendered_change=mutation))
for label, mutation in [
    ('wrong actual image', lambda v: v.update(Image='wrong')),
    ('wrong actual argv', lambda v: v['Config'].update(Cmd=['--help'])),
    ('actual credential env', lambda v: v['Config']['Env'].append('COMPOSER_AUTH=secret')),
    ('actual healthcheck', lambda v: v['Config'].update(Healthcheck={'Test': ['CMD', 'php']})),
    ('actual redirected mount', lambda v: v['Mounts'][2].update(Destination='/app/scripts/hybrid/composer-projection.php')),
    ('actual writable root', lambda v: v['HostConfig'].update(ReadonlyRootfs=False)),
    ('actual network bridge', lambda v: v['HostConfig'].update(NetworkMode='bridge')),
    ('actual privileged', lambda v: v['HostConfig'].update(Privileged=True)),
    ('actual running state', lambda v: v['State'].update(Status='running', Running=True, Pid=10)),
    ('actual foreign owner', lambda v: v['Config']['Labels'].update({'com.docker.compose.project': 'foreign'}))]:
    case('actual rejects before start and cleans: ' + label, lambda label=label, mutation=mutation: stub_probe(label, actual_change=mutation))
for failure in ['create', 'ps', 'inspect', 'start', 'logs', 'down', 'absence']:
    case('failure cleanup: ' + failure, lambda failure=failure: stub_probe(failure, fail=failure))
case('stub returns actual process exit and final output', lambda: stub_probe('exit'))
case('caller credential environment rejects before Docker', lambda: reject(lambda: ns['target_php'](['--version'], TREE, {'COMPOSER_AUTH': 'secret'}), 'Unadmitted'))
def mounts():
    values = []
    for paths in [[ROOT], [TREE / 'artisan', TREE / 'artisan'], [TREE / 'vendor', TREE / 'vendor/composer'], [TREE / 'missing']]:
        values.append(reject(lambda paths=paths: ns['target_php'](['--version'], TREE, readonly_inputs=paths)))
    link = TREE / 'symlink-probe'; link.symlink_to(TREE / 'artisan')
    try: values.append(reject(lambda: ns['target_php'](['--version'], TREE, readonly_inputs=[link]), 'Symlink forbidden'))
    finally: link.unlink()
    return values
case('ambient duplicate overlap missing and symlink overlays reject', mounts)
def record_run(args, **kw):
    result = real_run(args, **kw)
    if isinstance(args, list) and args[0] == 'docker':
        receipt['commands'].append({'argv': args, 'exit': result.returncode, 'stdout_sha256': sha((result.stdout or '').encode()), 'stderr_sha256': sha((result.stderr or '').encode())}); save()
    return result
def actual_receipts():
    targets = []
    for inv in sorted(set((OWN / 'tooling').glob('invocation-*')) - previous_invocations):
        if not (inv / 'execution.json').exists(): continue
        before = a.read_json(inv / 'before-inspect.json')[0]
        if before['Id'] == ID: continue
        after = a.read_json(inv / 'after-inspect.json')[0]; cleanup = a.read_json(inv / 'cleanup.json')
        assert before['State']['Status'] == 'created' and before['Config']['Healthcheck']['Test'] == ['NONE']
        assert before['HostConfig']['NetworkMode'] == 'none' and before['HostConfig']['ReadonlyRootfs'] and not before['HostConfig']['PortBindings']
        assert cleanup['absent'] and cleanup['container'] == before['Id']
        targets.append({'invocation': str(inv.relative_to(ROOT)), 'container': before['Id'], 'pre_start_validated': True, 'process_exit': after['State']['ExitCode'], 'cleanup_verified': True})
    receipt['actual_targets'] = targets; save()
subprocess.run = record_run
try:
    def genuine_php():
        result = ns['target_php'](['-r', 'fwrite(STDOUT, "literal $ tail"); fwrite(STDERR, "err-tail"); exit(7);'], TREE, readonly_inputs=[TREE / 'artisan'])
        assert result.returncode == 7 and result.stdout == 'literal $ tail' and result.stderr == 'err-tail', result
        return {'actual_exit': result.returncode, 'unterminated_stdout_stderr_preserved': True}
    case('genuine PHP pre-start checks nonzero exit literal dollars and cleanup', genuine_php)
    def genuine_defaults():
        result = ns['target_php'](['-r', 'echo getenv("APP_RUNTIME"), ":", getenv("APP_PROCESS");'], TREE, {'APP_RUNTIME': 'learning', 'APP_PROCESS': 'console'})
        assert result.returncode == 0 and result.stdout == 'learning:console'
        return {'exit': result.returncode, 'ordinary_environment_defaults': True}
    case('genuine normal argv environment defaults and cleanup', genuine_defaults)
    closure_calls = []
    def no_closure(): closure_calls.append(True); raise AssertionError('Unexpected source closure')
    ns['source_coverage_api'] = no_closure
    subject = ns['verified_build_subject'](TREE)
    case('authentic historical candidate uses production pre-start controls', lambda: {'roles': json.loads(subject['allowed_processes'])})
    def mutate(path, edit, expected):
        p = TREE / path; before = p.read_bytes(); receipt_before = (TREE / 'artifact.json').read_bytes()
        try:
            edit(p)
            if path != 'artifact.json':
                value = json.loads(receipt_before); inv = a.file_inventory(TREE); inv.pop('artifact.json'); value['files'] = inv
                value['autoload_sha256'] = a.digest(a.canonical({k: h for k, h in inv.items() if k == 'vendor/autoload.php' or k.startswith('vendor/composer/')}))
                a.write_json(TREE / 'artifact.json', value)
            return reject(lambda: ns['verified_build_subject'](TREE), expected)
        finally: p.write_bytes(before); (TREE / 'artifact.json').write_bytes(receipt_before)
    def widen(p):
        value = a.read_json(p); value['allowed_processes'] = ['http', 'console', 'unreviewed']; a.write_json(p, value)
    before_calls = len(receipt['commands'])
    case('original PL-H1 widened roles reject without target execution', lambda: mutate('artifact.json', widen, 'Committed allowed processes differ'))
    assert len(receipt['commands']) == before_calls
    case('original PL-H1 self-rehashed forged classmap rejects after fresh Composer', lambda: mutate('vendor/composer/autoload_classmap.php', lambda p: p.write_bytes(p.read_bytes().replace(b'return array(', b"return array(\n 'ReviewForgedClass' => $baseDir . '/bootstrap/runtime.php',", 1)), 'Fresh Composer generated bytes differ'))
    case('current subject repeats fresh plan finalize inspect', lambda: {'same_data': ns['assert_current_build_subject'](subject)['data'] == subject['data']})
    case('ordinary schema0 remains rejected', lambda: reject(lambda: ns['verify'](TREE), 'Quarantined candidate'))
    assert not closure_calls
finally:
    subprocess.run = real_run
    actual_receipts()
    assert a.file_inventory(TREE) == baseline
    shutil.rmtree(TREE)
    assert not TREE.exists() and (not (OWN / 'replays').exists() or not any((OWN / 'replays').iterdir()))
    assert sha((ROOT / 'scripts/hybrid/artifacts.py').read_bytes()) == receipt['common_sha256']
    receipt['candidate_removed'] = True; receipt['replays_removed'] = True; save()
for inv in sorted((OWN / 'tooling').glob('invocation-*')):
    if not (OUT / 'target-receipts' / inv.name).exists(): shutil.copytree(inv, OUT / 'target-receipts' / inv.name)
receipt.update(exit=0, decision='AUTHOR_PASS_HELD_V3_REQUIRES_INDEPENDENT_RECHECK', common_unchanged=True)
save()
print('AUTHOR PASS', len(receipt['cases']), 'cases;', len(receipt['actual_targets']), 'genuine target invocations', flush=True)

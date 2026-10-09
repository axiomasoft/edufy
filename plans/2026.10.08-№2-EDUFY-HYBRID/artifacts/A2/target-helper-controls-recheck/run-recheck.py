#!/usr/bin/env python3
"""Independent finite production-control recheck; no author harness is executed."""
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

sys.dont_write_bytecode = True
ROOT = Path('/home/vostrikov/projects/edufy')
OUT = Path(__file__).resolve().parent
PLAN = OUT.parents[2]
AUTHOR = OUT.parent / 'target-helper-controls-correction'
OWN = ROOT / 'storage/hybrid/target-helper-controls-recheck'
OLD = 'd109365cbe449ff4fe25152e728af1398211a5c725a2d3e0fd28d64bea4b84f1'
NEW = '50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431'
PATCH = '9b2ddde53e3e785eb7887c98755ff79e4516a338a52a10918b8ece23dc4635ba'
sha = lambda b: hashlib.sha256(b).hexdigest()
record = {'schema_version': 1, 'cases': [], 'commands': [], 'actual_targets': []}

def write(path, obj):
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(obj, ensure_ascii=False, sort_keys=True, indent=2) + '\n')

def save():
    write(OUT / 'review-receipt.json', record)

def case(name, operation):
    detail = operation()
    record['cases'].append({'name': name, 'passed': True, 'detail': detail})
    save()
    print('PASS', name, flush=True)

def reject(operation, text=None):
    try:
        operation()
    except (ValueError, KeyError, TypeError, json.JSONDecodeError) as error:
        if text is not None:
            assert text in str(error), str(error)
        return str(error)
    raise AssertionError('Unexpected acceptance')

def apply_in_memory(base, patch):
    """Independent exact unified-diff reader, including hunk length validation."""
    source = base.splitlines(keepends=True)
    lines = patch.splitlines(keepends=True)
    assert lines[:2] == ['--- a/scripts/hybrid/artifacts.py\n', '+++ b/scripts/hybrid/artifacts.py\n']
    output, cursor, i = [], 0, 2
    while i < len(lines):
        match = re.fullmatch(r'@@ -(\d+),(\d+) \+(\d+),(\d+) @@.*\n', lines[i])
        assert match, lines[i]
        old_at, old_n, new_at, new_n = map(int, match.groups())
        assert old_at - 1 >= cursor
        output.extend(source[cursor:old_at - 1]); cursor = old_at - 1
        assert len(output) == new_at - 1
        old_count = new_count = 0; i += 1
        while i < len(lines) and not lines[i].startswith('@@ '):
            line = lines[i]; marker, body = line[0], line[1:]
            assert marker in ' +-'
            if marker in ' -':
                assert source[cursor] == body
                cursor += 1; old_count += 1
            if marker in ' +':
                output.append(body); new_count += 1
            i += 1
        assert (old_count, new_count) == (old_n, new_n)
    output.extend(source[cursor:])
    return ''.join(output)

assert Path.cwd() == ROOT
assert subprocess.check_output(['git', 'rev-parse', '--show-toplevel'], text=True).strip() == str(ROOT)
assert subprocess.check_output(['git', 'check-ignore', str(OWN)], text=True).strip() == str(OWN)
assert not OWN.exists(), 'This independent review needs fresh owned scratch'
base = (ROOT / 'scripts/hybrid/artifacts.py').read_text()
patch = (AUTHOR / 'artifacts.py.proposed.v3.patch').read_text()
assert sha(base.encode()) == OLD and sha(patch.encode()) == PATCH
held = apply_in_memory(base, patch)
assert sha(held.encode()) == NEW
v2_patch = (OUT.parent / 'build-subject-provenance-correction/artifacts.py.proposed.v2.patch').read_text()
assert sha(v2_patch.encode()) == '36412ba02e9fe7a635744d3f91a86e79913652ea93f2fc4959f9841aa60c12e9'
v2 = apply_in_memory(base, v2_patch)
ns = {'__name__': 'independent_held_v3', '__file__': str(ROOT / 'scripts/hybrid/artifacts.py')}
exec(compile(held, '<exact-held-v3>', 'exec'), ns)
production_target = ns['target_php']
production_container = ns['_target_container']

# Only destination routing: the compiled production function and its validations
# remain exactly unchanged. This local helper delegates every path check to the
# production local() and changes the one control-directory argument only.
production_local = ns['local']
def own_local(value, **kw):
    if str(value) == 'storage/hybrid/a2-tooling':
        value = OWN / 'tooling'
    return production_local(value, **kw)
ns['local'] = own_local
ns['_BUILD_REPLAY_ROOT'] = str(OWN / 'replays')
OWN.mkdir(parents=True)
WORK = OWN / 'output'
WORK.mkdir()
(WORK / 'inert.txt').write_text('independent read-only input\n')
real_run = subprocess.run
record.update(cwd=str(ROOT), git_root=str(ROOT), scratch_ignored=True,
    old_source_sha256=OLD, exact_patch_sha256=PATCH, reconstructed_module_sha256=NEW,
    compiled_function_unchanged=True, destination_routing_only=True,
    actual_execution_of_unsafe_fixtures=False, source_closure_calls=0)

def preservation():
    def bodies(source):
        lines = source.splitlines(keepends=True)
        return {node.name: ''.join(lines[node.lineno-1:node.end_lineno]) for node in ast.parse(source).body if isinstance(node, ast.FunctionDef)}
    before, after = bodies(v2), bodies(held)
    same = [name for name in before if name != 'target_php']
    assert all(before[name] == after[name] for name in same)
    assert set(after) - set(before) == {'_target_container'}
    first = v2.index('def target_php('); last = v2.index('def unpack_package(', first)
    new_first = held.index('def _target_container('); new_last = held.index('def unpack_package(', new_first)
    assert v2[:first] == held[:new_first] and v2[last:] == held[new_last:]
    return {'all_v2_function_bytes_preserved_except': 'target_php', 'unchanged_functions': same,
            'outside_helper_bytes_identical': True, 'source_gate_recursion_added': False}
case('v2 provenance factory current replay verify closure promotion byte preservation', preservation)

def author_readback():
    terminal = json.loads((AUTHOR / 'terminal-result.json').read_text())
    index_file = AUTHOR / 'evidence-index.json'
    assert sha(index_file.read_bytes()) == terminal['evidence_index_sha256']
    index = json.loads(index_file.read_text())['files']
    assert len(index) == terminal['evidence_files'] == 888
    for path, expected_hash in index.items():
        assert sha((ROOT / path).read_bytes()) == expected_hash, path
    for field, path in [('probe_receipt_sha256', AUTHOR / 'probe-receipt.json'),
                        ('report_sha256', PLAN / 'execution/A2-target-helper-controls-correction.md'),
                        ('stdout_sha256', AUTHOR / 'stdout.log'), ('stderr_sha256', AUTHOR / 'stderr.log')]:
        assert sha(path.read_bytes()) == terminal[field]
    for path, expected_hash in terminal['original_RED_evidence'].items():
        assert sha((ROOT / path).read_bytes()) == expected_hash
    assert terminal['script_exit'] == terminal['shell_exit'] == 0
    receipt = json.loads((AUTHOR / 'probe-receipt.json').read_text())
    assert len(receipt['cases']) == terminal['cases'] == 36 and all(c['passed'] for c in receipt['cases'])
    assert len(receipt['actual_targets']) == terminal['genuine_target_invocations'] == 10
    actual = []
    for target in receipt['actual_targets']:
        directory = AUTHOR / 'target-receipts' / Path(target['invocation']).name
        before = json.loads((directory / 'before-inspect.json').read_text())[0]
        after = json.loads((directory / 'after-inspect.json').read_text())[0]
        rendered = json.loads((directory / 'rendered-config.json').read_text())
        literal = json.loads((directory / 'compose.json').read_text())
        cleanup = json.loads((directory / 'cleanup.json').read_text())
        commands = json.loads((directory / 'commands.json').read_text())
        assert rendered == literal
        assert before['Id'] == target['container'] == after['Id'] == cleanup['container']
        assert before['State']['Status'] == 'created' and after['State']['Status'] == 'exited'
        # Validate the complete actual container using independently checked
        # expected contract, then check literal command ordering separately.
        service = json.loads(json.dumps(literal['services']['tooling']).replace('$$', '$'))
        image = json.loads((directory / 'image-inspect.json').read_text())[0]
        production_container(before, before['Id'], service, image['Config'], literal['name'], created=True)
        production_container(after, after['Id'], service, image['Config'], literal['name'], created=False)
        assert before['Config'] == after['Config'] and before['Mounts'] == after['Mounts']
        argv = [c['argv'] for c in commands]
        create = next(i for i,a in enumerate(argv) if 'create' in a)
        start = next(i for i,a in enumerate(argv) if a[:2] == ['docker','start'])
        inspect = [i for i,a in enumerate(argv) if a[:2] == ['docker','inspect'] and a[-1] == before['Id']]
        assert create < inspect[0] < start < inspect[1]
        assert cleanup['absent'] and cleanup['compose_down_exit'] == 0
        assert ('no such object: '+before['Id']) in (directory / 'absence.log').read_text().lower()
        assert argv[-1][-4:] == ['ps','-a','-q','tooling']
        actual.append({'container': before['Id'], 'before_start_contract_checked': True,
                       'exit': after['State']['ExitCode'], 'exact_absence_receipt': True})
    return {'index_hashes_verified': len(index), 'author_cases': 36, 'direct_production_calls': actual,
            'author_harness_executed': False, 'all_prior_raw_tests_rerun': False}
case('author hash index report command linkage and ten actual production receipts', author_readback)

# A fixture is composed independently from the contract, not copied from an
# author's wrapper/inspection. Every negative uses this subprocess stub ONLY.
FAKE_ID = 'f' * 64
IMAGE = 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
def actual_fixture(service, project, exited=False):
    return {'Id': FAKE_ID, 'Image': IMAGE, 'Path': 'php', 'Args': service['command'],
        'Config': {'Image': IMAGE, 'Entrypoint': ['php'], 'Cmd': service['command'],
            'User': service['user'], 'WorkingDir': '/app', 'Tty': False, 'OpenStdin': False,
            'Env': ['PATH=/usr/bin'] + [k+'='+v for k,v in service['environment'].items()],
            'Healthcheck': {'Test': ['NONE']}, 'Labels': {'com.docker.compose.project': project,
                'com.docker.compose.service': 'tooling', 'com.docker.compose.container-number': '1',
                'net.edufy.purpose': 'hybrid-a2-tooling'}},
        'HostConfig': {'NetworkMode': 'none', 'ReadonlyRootfs': True, 'PortBindings': {},
            'PublishAllPorts': False, 'Privileged': False, 'PidMode': '', 'IpcMode': 'private',
            'UTSMode': '', 'Runtime': 'runc', 'RestartPolicy': {'Name': 'no'}, 'AutoRemove': False,
            'Tmpfs': {'/tmp': 'mode=1777'}},
        'Mounts': [{'Type': m['type'], 'Source': m['source'], 'Destination': m['target'],
            'RW': not m.get('read_only', False), 'Propagation': 'rprivate'} for m in service['volumes']],
        'NetworkSettings': {'Networks': {'none': {}}, 'Ports': {}},
        'State': {'Running': False, 'Paused': False, 'Restarting': False, 'Dead': False,
            'Pid': 0, 'Status': 'exited' if exited else 'created', 'ExitCode': 7 if exited else 0,
            'StartedAt': '2026-10-09T12:00:00Z' if exited else '0001-01-01T00:00:00Z',
            'Error': '', 'OOMKilled': False}}

def stub(rendered_edit=None, actual_edit=None, failure=None, expect_reject=True):
    events, state = [], {'created': False, 'started': False, 'removed': False}
    configuration = None
    def fake(argv, **kw):
        nonlocal configuration
        assert argv[0] == 'docker'
        def result(code=0, out='', err=''):
            events.append({'argv': argv, 'exit': code, 'stdout': out, 'stderr': err})
            return subprocess.CompletedProcess(argv, code, out, err)
        if 'compose' in argv:
            configuration = json.loads(Path(argv[argv.index('-f')+1]).read_text())
            if 'config' in argv:
                changed = copy.deepcopy(configuration)
                if rendered_edit: rendered_edit(changed['services']['tooling'])
                return result(out=json.dumps(changed))
            if 'ps' in argv:
                if failure == 'lookup' and state['created'] and not state['removed']:
                    return result(1, err='injected owned lookup unavailable')
                return result(out=FAKE_ID if state['created'] and not state['removed'] else '')
            if 'create' in argv:
                state['created'] = True
                return result(1 if failure == 'partial-create' else 0, err='partial create failure' if failure == 'partial-create' else '')
            if 'down' in argv:
                if failure in ('down-fallback', 'cleanup-unavailable'):
                    return result(1, err='injected down failure')
                state['removed'] = True; return result()
        if argv[:3] == ['docker','image','inspect']:
            return result(out=json.dumps([{'Id': IMAGE, 'Config': {'Env': ['PATH=/usr/bin']}}]))
        if argv[:2] == ['docker','inspect']:
            assert argv[-1] == FAKE_ID
            if state['removed']:
                return result(1, err='Cannot connect to Docker daemon' if failure == 'absence-proof' else 'Error: No such object: '+FAKE_ID)
            if failure == 'inspect': return result(1, err='injected actual inspect unavailable')
            if failure == 'cleanup-unavailable' and state['started']:
                return result(1, err='Cannot connect to Docker daemon')
            service = json.loads(json.dumps(configuration['services']['tooling']).replace('$$','$'))
            value = actual_fixture(service, configuration['name'], state['started'])
            if actual_edit: actual_edit(value)
            return result(out=json.dumps([value]))
        if argv[:2] == ['docker','start']:
            assert rendered_edit is None and actual_edit is None, 'Unsafe mutation reached execution'
            if failure == 'start': return result(1, err='injected start failure')
            state['started'] = True; return result(7, out='dollar $ tail')
        if argv[:2] == ['docker','logs']:
            return result(1 if failure == 'logs' else 0, out='dollar $ tail', err='injected logs failure' if failure == 'logs' else 'err-tail')
        if argv[:2] == ['docker','rm']:
            assert argv == ['docker','rm','--force',FAKE_ID]
            state['removed'] = True; return result()
        raise AssertionError(argv)
    subprocess.run = fake
    try:
        call = lambda: production_target(['-r','echo "$";'], WORK, readonly_inputs=[WORK/'inert.txt'])
        if expect_reject:
            reason = reject(call)
        else:
            value = call()
            assert value.returncode == 7 and value.stdout == 'dollar $ tail' and value.stderr == 'err-tail'
            reason = None
        assert not rendered_edit or (not state['created'] and not state['started'])
        assert not actual_edit or (state['created'] and not state['started'])
        assert not state['created'] or state['removed'] or failure == 'cleanup-unavailable'
        if state['created']: assert any('down' in e['argv'] for e in events)
        return {'reason': reason, 'actual_execution': False, 'state': state, 'commands': events}
    finally:
        subprocess.run = real_run

originals = [
    ('wrong image', lambda s: s.update(image='unadmitted-image:latest')),
    ('shell entrypoint', lambda s: s.update(entrypoint=['sh','-c'])),
    ('credential DB environment', lambda s: s['environment'].update(COMPOSER_AUTH='forbidden',DATABASE_URL='forbidden')),
    ('RO overlay on executable', lambda s: next(m for m in s['volumes'] if m['source'] == str(WORK/'inert.txt')).update(target='/app/scripts/hybrid/composer-projection.php')),
    ('executable healthcheck', lambda s: s.update(healthcheck={'test':['CMD','php','-r','exit(0);']}))]
for name, edit in originals:
    case('original BS-R1 rendered rejection before create: '+name, lambda edit=edit: stub(rendered_edit=edit))
for name, edit in [
    ('ID', lambda v: v.update(Id='e'*64)),
    ('image', lambda v: v.update(Image='unadmitted')),
    ('entrypoint', lambda v: v['Config'].update(Entrypoint=['sh'])),
    ('argv', lambda v: v.update(Args=['--help'])),
    ('environment', lambda v: v['Config']['Env'].append('DATABASE_URL=forbidden')),
    ('healthcheck', lambda v: v['Config'].update(Healthcheck={'Test':['CMD','php']})),
    ('foreign owner', lambda v: v['Config']['Labels'].update({'com.docker.compose.project':'foreign'})),
    ('writable root', lambda v: v['HostConfig'].update(ReadonlyRootfs=False)),
    ('host network', lambda v: v['HostConfig'].update(NetworkMode='host')),
    ('published ports', lambda v: v['HostConfig'].update(PortBindings={'80/tcp':[{'HostPort':'80'}]})),
    ('device', lambda v: v['HostConfig'].update(Devices=[{'PathOnHost':'forbidden'}])),
    ('security option', lambda v: v['HostConfig'].update(SecurityOpt=['seccomp=unconfined'])),
    ('host PID', lambda v: v['HostConfig'].update(PidMode='host')),
    ('mount source', lambda v: v['Mounts'][0].update(Source=str(WORK))),
    ('mount target', lambda v: v['Mounts'][-1].update(Destination='/app/scripts/hybrid/composer-projection.php')),
    ('mount RW', lambda v: v['Mounts'][-1].update(RW=True)),
    ('mount type', lambda v: v['Mounts'][0].update(Type='volume')),
    ('previous start', lambda v: v['State'].update(StartedAt='2026-10-09T12:00:00Z'))]:
    case('actual pre-start rejection and owned cleanup: '+name, lambda edit=edit: stub(actual_edit=edit))
for failure in ['partial-create','lookup','inspect','start','logs','down-fallback','absence-proof','cleanup-unavailable']:
    case('failure cleanup and fail-closed outcome: '+failure, lambda failure=failure: stub(failure=failure))
case('stub actual exit stdout stderr dollars preserved', lambda: stub(expect_reject=False))

def inputs():
    errors = []
    for writable, readonly, env in [(ROOT,[],None),(WORK,[ROOT],None),
        (WORK,[WORK/'inert.txt',WORK/'inert.txt'],None),(WORK,[WORK/'missing'],None),
        (WORK,[],{'DATABASE_URL':'forbidden'})]:
        errors.append(reject(lambda writable=writable, readonly=readonly, env=env:
            production_target(['--version'],writable,env,readonly_inputs=readonly)))
    link = WORK/'link'; link.symlink_to(WORK/'inert.txt')
    try: errors.append(reject(lambda: production_target(['--version'],WORK), 'Symlink forbidden'))
    finally: link.unlink()
    return errors
case('bounded output immutable input and environment rejection before Docker', inputs)

def record_real(argv, **kw):
    result = real_run(argv, **kw)
    if argv[0] == 'docker':
        record['commands'].append({'argv': argv, 'exit': result.returncode,
            'stdout_sha256':sha(result.stdout.encode()), 'stderr_sha256':sha(result.stderr.encode())})
        save()
    return result

def real_positive():
    result = production_target(['-r','fwrite(STDOUT, "literal $ tail"); fwrite(STDERR, "err-tail"); exit(7);'],WORK,readonly_inputs=[WORK/'inert.txt'])
    assert result.returncode == 7 and result.stdout == 'literal $ tail' and result.stderr == 'err-tail'
    return {'exit':7,'literal_dollars_and_unterminated_chunks':True,'extra_env_none_default':True}

def real_translation():
    result = production_target(['-r','echo $argv[1], ":", getenv("APP_RUNTIME"), ":", getenv("APP_PROCESS");',str(WORK/'inert.txt')],WORK,{'APP_RUNTIME':'learning','APP_PROCESS':'console'})
    assert result.returncode == 0 and result.stdout == '/app/'+str((WORK/'inert.txt').relative_to(ROOT))+':learning:console'
    return {'exit':0,'path_translation_and_allowed_environment':True}

subprocess.run = record_real
try:
    case('genuine direct production pre-start default dollar exit7 tail cleanup',real_positive)
    case('genuine direct production path translation intended environment cleanup',real_translation)
finally:
    subprocess.run = real_run

def own_readback():
    for directory in sorted((OWN/'tooling').glob('invocation-*')):
        if not (directory/'execution.json').exists(): continue
        before = json.loads((directory/'before-inspect.json').read_text())[0]
        if before['Id'] == FAKE_ID: continue
        after = json.loads((directory/'after-inspect.json').read_text())[0]
        cleanup = json.loads((directory/'cleanup.json').read_text())
        expected = json.loads((directory/'compose.json').read_text())
        assert expected == json.loads((directory/'rendered-config.json').read_text())
        service = json.loads(json.dumps(expected['services']['tooling']).replace('$$','$'))
        image = json.loads((directory/'image-inspect.json').read_text())[0]
        production_container(before,before['Id'],service,image['Config'],expected['name'],created=True)
        production_container(after,after['Id'],service,image['Config'],expected['name'],created=False)
        assert before['State']['Status'] == 'created' and cleanup['absent'] and cleanup['container'] == before['Id']
        # Fresh independent exact-ID absence confirmation, never global discovery.
        absence = real_run(['docker','inspect',before['Id']],text=True,capture_output=True)
        assert absence.returncode != 0 and ('no such object: '+before['Id']) in absence.stderr.lower()
        record['commands'].append({'argv':absence.args,'exit':absence.returncode,
            'stdout_sha256':sha(absence.stdout.encode()),'stderr_sha256':sha(absence.stderr.encode())})
        (directory/'independent-absence.txt').write_text(absence.stdout+absence.stderr)
        record['actual_targets'].append({'container':before['Id'],'invocation':str(directory.relative_to(ROOT)),
            'pre_start_contract_checked':True,'exit':after['State']['ExitCode'],'exact_absence_verified':True})
    assert len(record['actual_targets']) == 2
    return record['actual_targets']
case('fresh actual inspections and exact owned ID absence readback',own_readback)

# No affected factory logic exists: exact byte comparison plus author's direct
# integration receipts retain the separate v2 proof without replaying unchanged
# Composer workload. Postapply original forgeries/current replay remain required.
assert production_target is ns['target_php'] and production_container is ns['_target_container']
assert sha((ROOT/'scripts/hybrid/artifacts.py').read_bytes()) == OLD
shutil.rmtree(WORK)
assert not WORK.exists()
assert not (OWN/'replays').exists()
for directory in (OWN/'tooling').glob('invocation-*'):
    shutil.copytree(directory,OUT/'target-receipts'/directory.name)
record.update(decision='PASS_HELD_V3_PRODUCTION_CONTROLS',script_exit=0,common_source_applied=False,
    scratch_output_removed=True,replays_created=False,common_source_unchanged=True,
    source_lease={'path':'scripts/hybrid/artifacts.py','old_sha256':OLD,'new_sha256':NEW,
        'patch_sha256':PATCH,'requires_root_integration_then_postapply_regression':True},
    provenance_regressions_rerun=False,provenance_rationale='all v2 factory/current replay/verify/promotion bytes unchanged; ten author direct-production receipts independently verified',
    required_postapply=['ordinary schema0 refusal and candidate verification','authentic/current subjects',
        'original widened-role and self-rehashed classmap forgeries','verify closure/edge and promotion failures'])
save()
print('INDEPENDENT PASS',len(record['cases']),'cases;',len(record['actual_targets']),'genuine direct production calls',flush=True)

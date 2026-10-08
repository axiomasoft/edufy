#!/usr/bin/env python3
"""Independent bounded review; held common patch is compiled only in memory."""
import ast
import copy
import dataclasses
import importlib.util
import inspect
import json
from pathlib import Path
import re
import shutil
import subprocess
import sys
import time
from unittest import mock

ROOT = Path('/home/vostrikov/projects/edufy')
OUT = Path(__file__).resolve().parent
SCRATCH = ROOT / 'storage/hybrid/primary-launch-implementation-review'
SCRATCH.mkdir(parents=True, exist_ok=True)
sys.dont_write_bytecode = True
sys.path.insert(0, str(ROOT / 'scripts/hybrid'))
import artifacts as a

def load(name, path):
    spec = importlib.util.spec_from_file_location(name, path)
    module = importlib.util.module_from_spec(spec)
    sys.modules[name] = module
    spec.loader.exec_module(module)
    return module

launch = load('independent_primary_launch', ROOT / 'scripts/hybrid/primary-launch.py')
launch.OWNED = SCRATCH
# The existing target runner's exact logic, with only its receipt directory redirected.
# No source file is changed, and no outside-lease tool receipt is emitted.
target_source = inspect.getsource(a.target_php)
assert target_source.count("storage/hybrid/a2-tooling") == 1
exec(compile(target_source.replace('storage/hybrid/a2-tooling',
    'storage/hybrid/primary-launch-implementation-review/tooling'), '<review-receipt-routing>', 'exec'), a.__dict__)

author = OUT.parent / 'primary-launch-implementation'
terminal = a.read_json(author / 'terminal-result.json')
start_hashes = {p: a.digest((ROOT / p).read_bytes()) for p in terminal['source_tools_sha256']}
assert start_hashes == terminal['source_tools_sha256']
assert a.digest((author / 'artifacts.py.proposed.patch').read_bytes()) == terminal['held_common_patch_sha256']
assert a.digest((author / 'implementation-receipt.json').read_bytes()) == terminal['receipt_sha256']
result = {'cwd': str(Path.cwd()), 'git_root': subprocess.check_output(['git', 'rev-parse', '--show-toplevel'], text=True).strip(),
          'entry_head': subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip(),
          'start_hashes': start_hashes, 'cases': []}
assert result['cwd'] == result['git_root'] == str(ROOT)

def case(name, fn):
    stamp = time.monotonic()
    value = fn()
    result['cases'].append({'name': name, 'passed': True, 'elapsed_ms': int((time.monotonic()-stamp)*1000), 'detail': value})
    print('PASS', name, flush=True)

def reject(fn, message=None):
    try: fn()
    except (ValueError, KeyError) as error:
        if message: assert message in str(error), str(error)
        return str(error)
    raise AssertionError('Unexpected acceptance')

tree = SCRATCH / 'learning-cold'
if tree.exists():
    assert a.file_inventory(tree) == a.file_inventory(ROOT / 'storage/hybrid/primary-launch-implementation/learning-cold')
else:
    shutil.copytree(ROOT / 'storage/hybrid/primary-launch-implementation/learning-cold', tree)

def immutable_inputs():
    manifest = a.document(launch.INPUT_REVISION, 'artifacts')
    paths = {}
    for profile in manifest['profiles'].values():
        for record in profile['source_files']:
            assert paths.setdefault(record['path'], record['sha256']) == record['sha256']
    for revision in [launch.SOURCE_REVISION, launch.INPUT_REVISION]:
        query = ''.join(revision + ':' + p + '\n' for p in paths).encode()
        output = subprocess.check_output(['git', 'cat-file', '--batch'], input=query)
        offset = 0
        for path, digest in paths.items():
            end = output.index(b'\n', offset)
            oid, kind, size = output[offset:end].split()
            assert kind == b'blob'
            offset = end+1
            content = output[offset:offset+int(size)]
            assert a.digest(content) == digest, path
            offset += int(size)+1
        assert offset == len(output)
    return {'positive_unique_paths': len(paths), 'source_revision': launch.SOURCE_REVISION, 'input_revision': launch.INPUT_REVISION}
case('positive pins match both immutable historical revisions', immutable_inputs)

subject = launch._candidate_subject(tree)
spec = launch._derive(subject, 'learning', 'console', 'cold', True)
case('exact historical candidate provenance', lambda: {'subject_sha256': a.digest(subject.data), 'files': len(json.loads(subject.inventory))})
primary_dir = SCRATCH / ('fresh-primary' if not (SCRATCH / 'fresh-primary').exists() else 'fresh-primary-final')
actual = launch.execute_primary(spec, primary_dir)

def primary_proof():
    evidence = json.loads(actual.evidence)
    artifact = a.read_json(tree / 'artifact.json')
    config = a.read_json(primary_dir / 'before-inspect.json')
    env = dict(e.split('=', 1) for e in config['Config']['Env'])
    assert artifact['runtime'] == env['APP_RUNTIME'] == 'learning'
    assert env['APP_PROCESS'] == 'console' and 'console' in artifact['allowed_processes']
    assert artifact['schema_version'] == 0
    assert evidence['exit'] == 255 and (primary_dir / 'stdout').read_bytes() == b''
    error = (primary_dir / 'stderr').read_text()
    assert 'Runtime/process does not match the artifact.' in error and '/app/artisan(11): edufy_runtime_preflight()' in error
    assert 'undefined function' not in error.lower()
    assert evidence['source_before_sha256'] == evidence['source_after_sha256']
    assert a.read_json(primary_dir / 'cleanup.json')['exit'] == 0
    return evidence
case('fresh real native artisan reaches schema0-only quarantine rejection', primary_proof)

def pending_forgery():
    checks = [reject(lambda: launch._derive_launch(subject, 'learning', 'console', 'cold'), 'LA_1_INDEPENDENT_REVIEW_PENDING'),
              reject(lambda: launch.validate_current_launch(actual, subject, 'learning', 'console', 'cold'), 'INDEPENDENT_REVIEW_PENDING')]
    for fake in [json.loads(actual.evidence), dataclasses.replace(actual), object(), None]:
        checks.append(reject(lambda: launch.validate_current_launch(fake, subject, 'learning', 'console', 'cold'), 'LA_FOREIGN_OR_STALE_OBJECT'))
    with mock.patch.object(launch, '_EPOCH', 'fresh-independent-epoch'):
        checks.append(reject(lambda: launch.validate_current_launch(actual, subject, 'learning', 'console', 'cold'), 'LA_FOREIGN_OR_STALE_OBJECT'))
    for args in [('learning','http','cold'), ('core','console','cold'), ('learning','console','cached')]:
        checks.append(reject(lambda: launch.validate_current_launch(actual, subject, *args), 'LA_CONTEXT_REUSE'))
    assert launch.LAUNCH_AUTHORITY_REVISION is None and not launch.REVIEWED_STARTUPS
    return checks
case('pending authority forged objects stale epochs role variants reject', pending_forgery)

def independent_config_negatives():
    base = a.read_json(primary_dir / 'before-inspect.json')
    mutations = [lambda x: x['Config'].update(User='0:0'), lambda x: x['Config'].update(Hostname='elsewhere'),
        lambda x: x['Config'].update(OpenStdin=True), lambda x: x['Config'].update(Tty=True),
        lambda x: x['HostConfig'].update(VolumesFrom=['foreign']), lambda x: x['HostConfig'].update(Tmpfs={'/tmp':'rw'}),
        lambda x: x['HostConfig'].update(Devices=[{'PathOnHost':'/dev/sda'}]), lambda x: x['HostConfig'].update(Privileged=True),
        lambda x: x['HostConfig'].update(SecurityOpt=[]), lambda x: x['Mounts'][0].update(Propagation='rshared')]
    errors=[]
    for fn in mutations:
        cfg=copy.deepcopy(base); fn(cfg)
        errors.append(reject(lambda: launch._validate_config(cfg, spec)))
    return errors
case('10 independent effective-config adversarial cases', independent_config_negatives)

def startup_evidence():
    audit = json.loads(spec.audit)
    for name,digest in audit['evidence'].items():
        assert a.digest((author / 'native-audit' / name).read_bytes()) == digest, name
    for name,digest in audit['image_native_hash_evidence'].items():
        assert a.digest((author / 'native-hash-inspection' / name).read_bytes()) == digest, name
    state = launch.validate_state((author / 'native-audit/state.stdout').read_bytes(), '/diagnostic/source-load-state.php')
    assert state == audit['initial_state']
    startup = json.loads(spec.startup)
    assert state['php_version'] == startup['php_version']
    assert set(state['extensions']) == set(startup['extensions'])
    info = (author / 'native-audit/info.stdout').read_text()
    assert 'Redis Version => 6.3.0' in info
    observed = a.read_json(primary_dir / 'native-before-start.json')
    assert observed['files'] == audit['native_bytes']
    for p in observed['source_free_application_paths']: assert p['type']=='5'
    return {'raw_evidence_hashes': len(audit['evidence']) + len(audit['image_native_hash_evidence']),
            'selected_native_files': len(observed['files']), 'LA2_trust': 'still unresolved exact source/build/MINIT/RINIT/hooks binding'}
case('startup raw hashes extension names INI native bytes source-free evidence', startup_evidence)

# Strict unified-diff transformation in memory; never apply to disk or enable authority.
source = (ROOT / 'scripts/hybrid/artifacts.py').read_text().splitlines(keepends=True)
diff = (author / 'artifacts.py.proposed.patch').read_text().splitlines(keepends=True)
proposed=[]; cursor=0; i=2
while i<len(diff):
    match=re.match(r'@@ -(\d+),(\d+) \+(\d+),(\d+) @@', diff[i]); assert match, diff[i]
    old_start,old_count,new_start,new_count=map(int,match.groups())
    proposed.extend(source[cursor:old_start-1]); cursor=old_start-1; i+=1
    old_used=new_used=0
    while i<len(diff) and not diff[i].startswith('@@'):
        line=diff[i]; i+=1
        if line[0] in ' -':
            assert source[cursor]==line[1:]
            cursor+=1;old_used+=1
        if line[0] in ' +': proposed.append(line[1:]);new_used+=1
    assert old_used==old_count and new_used==new_count
proposed.extend(source[cursor:]); proposed_source=''.join(proposed)
ns={'__file__':str(ROOT/'scripts/hybrid/artifacts.py'),'__name__':'independent_held_hook_simulation'}
exec(compile(proposed_source, '<held-patch-memory-only>', 'exec'), ns)
ns['target_php']=a.target_php
ns['source_coverage_api']=lambda: (_ for _ in ()).throw(AssertionError('Build subject must never recurse into closure'))

def hook_baseline():
    proof=ns['verified_build_subject'](tree)
    newer=ns['assert_current_build_subject'](proof)
    assert newer['data']==proof['data']
    error=reject(lambda: ns['assert_current_build_subject'](dict(proof)), 'Foreign or stale build subject')
    try: proof['epoch']=object()
    except TypeError: pass
    else: raise AssertionError('Subject mutable')
    return {'data':json.loads(proof['data']),'foreign_dict':error,'source_closure_calls':0}
case('held hook baseline private immutable identity current replay no recursion', hook_baseline)

def hook_unbound_roles():
    path=tree/'artifact.json'; original=path.read_bytes()
    receipt=json.loads(original); receipt['allowed_processes']=['http','console','unreviewed']; a.write_json(path,receipt)
    try:
        proof=ns['verified_build_subject'](tree)
        return {'unexpected_acceptance':True,'forged_allowed_processes':receipt['allowed_processes'],
                'subject_data':json.loads(proof['data'])}
    finally:path.write_bytes(original)
case('REPRO held hook accepts uncommitted allowed_processes', hook_unbound_roles)

def hook_unbound_generated_classmap():
    path=tree/'vendor/composer/autoload_classmap.php'; receipt_path=tree/'artifact.json'
    original=path.read_bytes(); original_receipt=receipt_path.read_bytes()
    assert b'return array(' in original
    altered=original.replace(b'return array(', b"return array(\n    'ReviewForgedClass' => $baseDir . '/bootstrap/runtime.php',",1)
    path.write_bytes(altered)
    receipt=json.loads(original_receipt)
    inventory=a.file_inventory(tree); inventory.pop('artifact.json')
    receipt['files']=inventory
    receipt['autoload_sha256']=a.digest(a.canonical({p:h for p,h in inventory.items() if p=='vendor/autoload.php' or p.startswith('vendor/composer/')}))
    a.write_json(receipt_path,receipt)
    try:
        proof=ns['verified_build_subject'](tree)
        actual_map=json.loads(proof['classmap'])
        assert actual_map['ReviewForgedClass']=='bootstrap/runtime.php'
        return {'unexpected_acceptance':True,'classmap_mapping':{'ReviewForgedClass':actual_map['ReviewForgedClass']},
                'classmap_sha256':json.loads(proof['data'])['classmap_sha256'],
                'committed_inputs_unchanged':True,'source_bytes_unchanged':True,'packages_unchanged':True}
    finally:path.write_bytes(original);receipt_path.write_bytes(original_receipt)
case('REPRO held hook accepts invented generated classmap entry after self-receipting', hook_unbound_generated_classmap)

def current_and_source_negatives():
    proof=ns['verified_build_subject'](tree)
    path=tree/'artisan'; original=path.read_bytes(); path.write_bytes(original+b'\n// independent drift\n')
    try: error=reject(lambda: ns['assert_current_build_subject'](proof),'Artifact file inventory mismatch')
    finally:path.write_bytes(original)
    path=tree/'artifact.json'; original=path.read_bytes(); receipt=json.loads(original)
    receipt['input_manifest_sha256']['unreviewed']='0'*64;a.write_json(path,receipt)
    try: keys=reject(lambda:ns['verified_build_subject'](tree),'Build input manifest keys')
    finally:path.write_bytes(original)
    return [error,keys]
case('held hook current source drift and extra manifest keys reject', current_and_source_negatives)

result['end_hashes']={p:a.digest((ROOT/p).read_bytes()) for p in start_hashes}
assert result['end_hashes']==start_hashes
assert a.file_inventory(tree)==json.loads(subject.inventory)
result['exit']=0
result['held_patch']={'sha256':terminal['held_common_patch_sha256'],'applied':False,'decision':'MAJOR: generated metadata and process-role provenance are not committed replay'}
result['authority_grant']=False
result['accepted_source_positives']=0
result['accepted_owner_boots']=0
result['tooling_cleanups']=[]
for p in (SCRATCH/'tooling').glob('invocation-*/cleanup.log'):
    result['tooling_cleanups'].append({'path':str(p.relative_to(ROOT)),'sha256':a.digest(p.read_bytes())})
a.write_json(OUT/'review-receipt.json',result)
print('COMPLETE',len(result['cases']),'cases',flush=True)

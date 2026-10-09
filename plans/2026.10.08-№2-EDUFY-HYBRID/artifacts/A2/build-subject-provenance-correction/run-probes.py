#!/usr/bin/env python3
"""Finite held-v2 probes. Production source stays unchanged; Docker scope is exact invocation projects."""
import copy
import dataclasses
import importlib.util
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import time
import types
sys.dont_write_bytecode=True
ROOT=Path('/home/vostrikov/projects/edufy')
OUT=Path(__file__).resolve().parent
OWN=ROOT/'storage/hybrid/build-subject-provenance-correction'
assert Path.cwd()==ROOT and subprocess.check_output(['git','rev-parse','--show-toplevel'],text=True).strip()==str(ROOT)
assert subprocess.check_output(['git','check-ignore',str(OWN)],text=True).strip()
spec=importlib.util.spec_from_file_location('make_v2',OUT/'make-patch.py');maker=importlib.util.module_from_spec(spec);spec.loader.exec_module(maker)
source,patched=maker.proposed_source()
ns={'__file__':str(ROOT/'scripts/hybrid/artifacts.py'),'__name__':'held_v2'}
exec(compile(patched,'<held-v2-memory>','exec'),ns)
a=types.SimpleNamespace(**ns)
patch=''.join(__import__('difflib').unified_diff(source.splitlines(keepends=True),patched.splitlines(keepends=True),fromfile='a/scripts/hybrid/artifacts.py',tofile='b/scripts/hybrid/artifacts.py'))
(OUT/'artifacts.py.proposed.v2.patch').write_text(patch)
ns['_BUILD_REPLAY_ROOT']=str(OWN/'replays')
# Redirect only receipt output, preserving actual proposed helper validation.
target_source=__import__('inspect').getsource if False else patched[patched.index('def target_php('):patched.index('\n\ndef unpack_package(')]
assert target_source.count("storage/hybrid/a2-tooling")==1
exec(compile(target_source.replace('storage/hybrid/a2-tooling','storage/hybrid/build-subject-provenance-correction/tooling'),'<owned-receipt-routing>','exec'),ns)
closure_calls=[]
def no_coverage():
    closure_calls.append(True)
    raise AssertionError('Provenance factory must never recurse into source closure')
ns['source_coverage_api']=no_coverage
protected=json.loads((OUT.parent/'primary-launch-implementation/terminal-result.json').read_bytes())['source_tools_sha256']
protected.update({'scripts/hybrid/composer-projection.php':a.digest((ROOT/'scripts/hybrid/composer-projection.php').read_bytes()),'docker/compose.hybrid-tooling.yaml':a.digest((ROOT/'docker/compose.hybrid-tooling.yaml').read_bytes())})
start_hashes={p:a.digest((ROOT/p).read_bytes()) for p in protected}
assert start_hashes==protected
original_run=subprocess.run
calls=[]
controls=[]
active=None

def record_run(argv,**kwargs):
    if not isinstance(argv,list) or argv[0]!='docker': return original_run(argv,**kwargs)
    global active
    kwargs=dict(kwargs)
    if 'compose' in argv and 'up' in argv:
        pos=argv.index('up'); base=argv[:pos]
        create=original_run(base+['create'],**dict(kwargs,check=False))
        calls.append({'argv':base+['create'],'exit':create.returncode,'stdout':create.stdout,'stderr':create.stderr})
        assert create.returncode==0
        found=original_run(base+['ps','-a','-q','tooling'],**dict(kwargs,check=True)).stdout.strip()
        assert re.fullmatch('[0-9a-f]{12,64}',found)
        active=found
        insp=original_run(['docker','inspect',found],text=True,capture_output=True,check=True)
        details=json.loads(insp.stdout)[0]
        host=details['HostConfig']; mounts=details['Mounts']; config=details['Config']
        assert host['NetworkMode']=='none' and host['ReadonlyRootfs'] is True and not host.get('PortBindings')
        assert config['Entrypoint']==['php']
        assert config.get('Healthcheck',{}).get('Test')==['NONE']
        assert details['Image']=='sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
        assert details['State']['Status']=='created'
        assert all(m['Type']=='bind' or m['Type']=='tmpfs' for m in mounts)
        assert not any('DB_' in value or 'DATABASE_' in value for value in config['Env'])
        invocation=Path(argv[argv.index('-f',argv.index('-f')+1)+1]).parent
        rendered=original_run(base+['config','--format','json'],**dict(kwargs,check=True))
        (invocation/'rendered-config.json').write_text(rendered.stdout)
        (invocation/'before-inspect.json').write_text(insp.stdout)
        service=json.loads(rendered.stdout)['services']['tooling']
        expected={m['target']:(str(Path(m['source']).resolve()),not bool(m.get('read_only'))) for m in service['volumes']}
        actual={m['Destination']:(m['Source'],m['RW']) for m in mounts if m['Type']=='bind'}
        assert actual==expected
        assert actual['/app']==(str(ROOT),False)
        assert all(not rw or Path(path).is_relative_to(OWN) for path,rw in actual.values())
        assert len([m for m in service['volumes'] if m.get('read_only')])>=1
        assert service['network_mode']=='none' and not service.get('ports') and service['read_only']
        controls.append({'container':found,'invocation':str(invocation.relative_to(ROOT)),'pre_execution_controls':True,'readonly_mounts':sum(not rw for path,rw in actual.values()),'network':'none','ports':[],'db_env':False,'healthcheck':['NONE'],'image':details['Image']})
        active=found
    result=original_run(argv,**kwargs)
    calls.append({'argv':argv,'exit':result.returncode,'stdout_sha256':a.digest((result.stdout or '').encode()),'stderr_sha256':a.digest((result.stderr or '').encode())})
    if 'compose' in argv and 'up' in argv:
        after=original_run(['docker','inspect',active],text=True,capture_output=True,check=True)
        (invocation/'after-inspect.json').write_text(after.stdout)
        after_details=json.loads(after.stdout)[0]
        security_fields=['NetworkMode','ReadonlyRootfs','PortBindings','Privileged','CapAdd','CapDrop','Devices','Binds']
        assert all(after_details['HostConfig'].get(key)==details['HostConfig'].get(key) for key in security_fields)
        assert after_details['Mounts']==details['Mounts'] and after_details['Config']==details['Config']
        controls[-1]['process_exit']=after_details['State']['ExitCode']
    if 'compose' in argv and 'down' in argv:
        assert result.returncode==0
        gone=original_run(['docker','inspect',active],text=True,capture_output=True)
        assert gone.returncode!=0
        calls.append({'argv':['docker','inspect',active],'exit':gone.returncode,'purpose':'exact owned cleanup absence'})
        if controls and controls[-1]['container']==active: controls[-1]['cleanup_verified']=True
    return result
subprocess.run=record_run
TREE=OWN/'learning-cold'
if TREE.exists(): shutil.rmtree(TREE)
shutil.copytree(ROOT/'storage/hybrid/primary-launch-implementation/learning-cold',TREE)
baseline=a.file_inventory(TREE)
result={'cwd':str(ROOT),'git_root':str(ROOT),'entry_head':subprocess.check_output(['git','rev-parse','HEAD'],text=True).strip(),'cases':[],'start_hashes':start_hashes,
    'historical_red_receipt':{'path':str((OUT.parent/'primary-launch-implementation-review/review-receipt.json').relative_to(ROOT)),
      'sha256':a.digest((OUT.parent/'primary-launch-implementation-review/review-receipt.json').read_bytes())}}

def case(name,fn):
    stamp=time.monotonic(); detail=fn()
    result['cases'].append({'name':name,'passed':True,'elapsed_ms':int((time.monotonic()-stamp)*1000),'detail':detail})
    print('PASS',name,flush=True)
    save()

def save():
    result['target_commands']=calls;result['target_controls']=controls
    a.write_json(OUT/'probe-receipt.json',result)

def reject(fn,expected):
    try:fn()
    except ValueError as error:
        assert expected in str(error),(expected,str(error))
        return {'rejected':True,'reason':str(error)}
    raise AssertionError('Unexpected acceptance: '+expected)

def mutation(path,change,expected,fn=None):
    p=TREE/path;original=p.read_bytes();receipt=(TREE/'artifact.json').read_bytes()
    try:
        change(p)
        if path!='artifact.json':
            value=json.loads(receipt); inventory=a.file_inventory(TREE);inventory.pop('artifact.json')
            value['files']=inventory
            value['autoload_sha256']=a.digest(a.canonical({p:h for p,h in inventory.items() if p=='vendor/autoload.php' or p.startswith('vendor/composer/')}))
            for key,relative in [('packages_sha256','runtime/packages.json'),('projected_lock_sha256','composer.lock'),('composition_sha256','runtime/composition.json')]:value[key]=inventory[relative]
            a.write_json(TREE/'artifact.json',value)
        return reject(fn or (lambda:ns['verified_build_subject'](TREE)),expected)
    finally:p.write_bytes(original);(TREE/'artifact.json').write_bytes(receipt)

def json_change(field,value):
    def change(p):
        obj=json.loads(p.read_bytes());obj[field]=value;a.write_json(p,obj)
    return change

subject=None
def valid():
    global subject
    subject=ns['verified_build_subject'](TREE)
    assert json.loads(subject['allowed_processes'])==['http','console']
    assert 'ReviewForgedClass' not in json.loads(subject['classmap'])
    try:subject['epoch']=object()
    except TypeError:pass
    else:raise AssertionError('Subject mutable')
    return {'subject_data':json.loads(subject['data']),'classmap_entries':len(json.loads(subject['classmap'])),'immutable':True,'coverage_calls':len(closure_calls)}

try:
    case('valid authentic historical candidate fresh Composer generation',valid)
    for label,roles in [('PL-H1 original widened roles',['http','console','unreviewed']),('removed roles',['http']),('duplicate roles',['http','console','console']),('reordered roles',['console','http'])]:
        case(label,lambda roles=roles:mutation('artifact.json',json_change('allowed_processes',roles),'Committed allowed processes differ'))
    case('extra role hash',lambda:mutation('artifact.json',lambda p:a.write_json(p,dict(a.read_json(p),process_composition_sha256=dict(a.read_json(p)['process_composition_sha256'],unreviewed='0'*64))),'Process hash role set differs'))
    forged={
      'PL-H1 original forged classmap self-rehash':('vendor/composer/autoload_classmap.php',b'return array(',b"return array(\n    'ReviewForgedClass' => $baseDir . '/bootstrap/runtime.php',"),
      'forged PSR4':('vendor/composer/autoload_psr4.php',b'return array(',b"return array(\n    'ReviewForged\\\\' => array($baseDir . '/bootstrap'),"),
      'forged PSR0':('vendor/composer/autoload_namespaces.php',b'return array(',b"return array(\n    'ReviewForged' => array($baseDir . '/bootstrap'),"),
      'forged autoload files':('vendor/composer/autoload_files.php',b'return array(',b"return array(\n    'forged' => $baseDir . '/bootstrap/runtime.php',"),
      'forged InstalledVersions':('vendor/composer/InstalledVersions.php',b'<?php',b'<?php\n// forged metadata'),
      'forged installed versions data':('vendor/composer/installed.php',b'<?php',b'<?php\n// forged version data'),
      'forged loader payload never executed':('vendor/composer/autoload_classmap.php',b'<?php',b"<?php\nfile_put_contents(__DIR__ . '/unadmitted-effect', 'BAD');"),
      'stale generated autoload static':('vendor/composer/autoload_static.php',b'<?php',b'<?php\n// stale static map')}
    for label,(path,old,new) in forged.items():
        case(label,lambda path=path,old=old,new=new:mutation(path,lambda p:p.write_bytes(p.read_bytes().replace(old,new,1)),'Fresh Composer generated bytes differ'))
        assert not (TREE/'vendor/composer/unadmitted-effect').exists()
    case('forged projected root self-rehash',lambda:mutation('composer.json',json_change('description','forged root'),'Fresh projected composer.json differs'))
    case('forged projected lock self-rehash',lambda:mutation('composer.lock',json_change('content-hash','0'*32),'Fresh projected composer.lock differs'))
    case('forged projected closure edges self-rehash',lambda:mutation('runtime/packages.json',json_change('edges',[]),'Fresh Composer dependency edges differ'))
    def remove_package(p):
        obj=a.read_json(p);obj['packages'].pop(next(iter(obj['packages'])));a.write_json(p,obj)
    case('forged selected package closure self-rehash',lambda:mutation('runtime/packages.json',remove_package,'Fresh Composer package closure differs'))
    case('source byte mutation self-rehash',lambda:mutation('artisan',lambda p:p.write_bytes(p.read_bytes()+b'\n// mutation\n'),'Committed source bytes differ'))
    package_path='vendor/brick/math/src/BigNumber.php'
    case('package byte mutation self-rehash',lambda:mutation(package_path,lambda p:p.write_bytes(p.read_bytes()+b'\n// mutation\n'),'Committed package bytes differ'))
    case('toolchain mutation',lambda:mutation('artifact.json',lambda p:a.write_json(p,dict(a.read_json(p),toolchain=dict(a.read_json(p)['toolchain'],composer_sha256='0'*64))),'Fresh Composer toolchain differs'))
    case('current subject source mutation self-rehash',lambda:mutation('artisan',lambda p:p.write_bytes(p.read_bytes()+b'\n// current drift\n'),'Committed source bytes differ',lambda:ns['assert_current_build_subject'](subject)))
    case('current subject package mutation self-rehash',lambda:mutation(package_path,lambda p:p.write_bytes(p.read_bytes()+b'\n// current package drift\n'),'Committed package bytes differ',lambda:ns['assert_current_build_subject'](subject)))
    def record_drift(p):
        obj=a.read_json(p);name=next(iter(obj['packages']));obj['packages'][name]['record_sha256']='0'*64;a.write_json(p,obj)
    case('stale locked package record self-rehash',lambda:mutation('runtime/packages.json',record_drift,'Committed package provenance differs'))
    case('source manifest mutation self-rehash',lambda:mutation('runtime/source.json',json_change('package_roots',[]),'Committed source manifest differs'))
    case('current subject generated mutation self-rehash',lambda:mutation('vendor/composer/autoload_classmap.php',lambda p:p.write_bytes(p.read_bytes()+b'\n// drift\n'),'Fresh Composer generated bytes differ',lambda:ns['assert_current_build_subject'](subject)))
    case('copied subject rejected',lambda:reject(lambda:ns['assert_current_build_subject'](dict(subject)),'Foreign or stale build subject'))
    old_epoch=ns['_BUILD_SUBJECT_EPOCH'];ns['_BUILD_SUBJECT_EPOCH']=object()
    try:case('stale subject epoch rejected',lambda:reject(lambda:ns['assert_current_build_subject'](subject),'Foreign or stale build subject'))
    finally:ns['_BUILD_SUBJECT_EPOCH']=old_epoch
    case('serialized subject rejected',lambda:reject(lambda:ns['assert_current_build_subject'](subject['data']),'Foreign or stale build subject'))
    case('caller accepted flag rejected',lambda:reject(lambda:ns['verified_build_subject'](TREE,php='php'),'Build provenance requires pinned target tooling'))
    def current():
        new=ns['assert_current_build_subject'](subject);assert new['data']==subject['data'];return {'identical_data':True,'coverage_calls':len(closure_calls)}
    case('current subject actual replay succeeds without coverage recursion',current)
    case('schema0 never accepted by ordinary verify',lambda:reject(lambda:ns['verify'](TREE),'Quarantined candidate is not an accepted artifact'))
    case('ordinary candidate verify retains status',lambda:ns['verify'](TREE,_candidate=True))
    # Proposed mount-input rejection happens before target/config invocation.
    for label,paths,message in [('ambient root',[ROOT],'inside owned output'),('duplicate overlays',[TREE/'artisan',TREE/'artisan'],'Duplicate readonly'),('overlapping overlays',[TREE/'vendor',TREE/'vendor/brick/math'],'Overlapping readonly')]:
        case('readonly helper rejects '+label,lambda paths=paths,message=message:reject(lambda:ns['target_php'](['--version'],TREE,readonly_inputs=paths),message))
    symlink=TREE/'owned-symlink-probe'
    symlink.symlink_to(TREE/'artisan')
    try:case('readonly helper rejects symlink',lambda:reject(lambda:ns['target_php'](['--version'],TREE,readonly_inputs=[symlink]),'Symlink forbidden'))
    finally:symlink.unlink()
    assert not closure_calls
    assert a.file_inventory(TREE)==baseline
    assert not any((OWN/'replays').iterdir())
    result['end_hashes']={p:a.digest((ROOT/p).read_bytes()) for p in protected};assert result['end_hashes']==start_hashes
    result.update(exit=0,source_closure_calls=0,accepted_source_positives=0,accepted_owner_boots=0,accepted_LA_values=False,
        common_applied=False,original_tree_unchanged=True,zero_unadmitted_effects=True,patch_sha256=a.digest(patch.encode()))
    save()
    print('COMPLETE',len(result['cases']),'cases',len(controls),'owned target invocations',flush=True)
finally:
    subprocess.run=original_run
    save()

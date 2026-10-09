#!/usr/bin/env python3
"""Fresh isolated selected-source-record mechanism execution."""
from pathlib import Path
import ast,hashlib,importlib.util,json,shutil,subprocess,sys
R=Path('/home/vostrikov/projects/edufy');O=Path(__file__).parent
S=R/'storage/hybrid/a2-resume-runtime-record-review-20261009-b8361e';F=S/'fixture'
A=R/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/resume-record-bindings'
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
freeze=A/'freeze.json';assert sha(freeze)=='0be72ea14a46433be5e77e43ccd37a21aac8f56f68e9bbe29a516ebb9f457eab'
pins=json.loads(freeze.read_bytes())
for n,h in pins['source_files'].items():assert sha(R/n)==h,n
helper=R/'scripts/hybrid/artifacts.py';helper_pin=sha(helper)
assert helper_pin=='392c0a8a32b4294b45ac47eafc97e3448c506522dfe94c254eb619b6744bd186'
accepted=subprocess.run(['git','show','d0397ede:scripts/hybrid/artifacts.py'],capture_output=True,check=True).stdout
functions=lambda raw:{n.name:ast.dump(n,include_attributes=False) for n in ast.parse(raw).body if isinstance(n,ast.FunctionDef)}
old,current=functions(accepted),functions(helper.read_bytes())
for n in ['target_php','_target_container','local','file_inventory','digest','write_json','require']:assert current[n]==old[n],n
(O/'helper-route-check.json').write_text(json.dumps({'current_helper_sha256':helper_pin,'accepted_commit':'d0397ede','unchanged_target_and_dependencies':['target_php','_target_container','local','file_inventory','digest','write_json','require']},indent=2)+'\n')
continuation=len(sys.argv)>1 and sys.argv[1]=='relocated-2'
if not continuation:
    assert not S.exists();S.mkdir()
else:assert F.is_dir()
original_fixture=R/'storage/hybrid/a2-resume-record-bindings-20261009/fixture'
for p in original_fixture.rglob('*'):
    assert not p.is_symlink(),str(p)
    assert '.env' not in p.parts and 'Insiders' not in p.parts,str(p)
if not continuation:shutil.copytree(original_fixture,F)
classmap=F/'vendor/composer/autoload_classmap.php'
old_path='/app/'+original_fixture.relative_to(R).as_posix()
new_path='/app/'+F.relative_to(R).as_posix()
raw=classmap.read_bytes();classmap.write_bytes(raw.replace(old_path.encode(),new_path.encode()))
(O/'fixture-relocation.json').write_text(json.dumps({'path':str(classmap),'before_sha256':hashlib.sha256(raw).hexdigest(),'after_sha256':sha(classmap),'from':old_path,'to':new_path,'scope':'Generated fixture classmap path relocation only; all vendor/runtime source bytes preserved'},indent=2)+'\n')
for n,h in pins['source_files'].items():
    dst=F/n;dst.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(R/n,dst);assert sha(dst)==h
spec=importlib.util.spec_from_file_location('reviewed_target',helper);m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
original=m.subprocess.run
def inventory():return {p.relative_to(F).as_posix():sha(p) for p in F.rglob('*') if p.is_file()}
for mode in ['extract-records','runtime-records']:
    label=mode+('-relocated-2' if continuation else '')
    readonly=mode.startswith('runtime');before=inventory();commands=[];state={'rendered':None,'prestart':False}
    def observed(argv,*args,**kw):
        if 'create' in argv:assert state['rendered'] is not None
        if argv[:2]==['docker','start']:assert state['prestart']
        result=original(argv,*args,**kw)
        commands.append({'argv':argv,'exit':result.returncode,'stdout':result.stdout,'stderr':result.stderr})
        if 'config' in argv and '--format' in argv:
            config=json.loads(result.stdout);assert set(config['services'])=={'tooling'}
            service=config['services']['tooling'];assert service['image']=='sha256:'+pins['image_sha256']
            assert service['network_mode']=='none' and service['read_only'] and not service.get('ports')
            assert service['command']==['/app/tests/Architecture/Runtime/SourceExpressionAvailability/driver.php','--'+mode,'/app/'+F.relative_to(R).as_posix()]
            for v in service['volumes']:
                assert v.get('read_only') or Path(v['source']).is_relative_to(S) or Path(v['source']).parent.parent==R/'storage/hybrid/a2-tooling'
            if readonly:assert any(v['source']==str(F) and v['read_only'] for v in service['volumes'])
            state['rendered']=config
        if argv[:2]==['docker','inspect'] and result.returncode==0:
            objs=json.loads(result.stdout);assert len(objs)==1;c=objs[0]
            assert c['HostConfig']['ReadonlyRootfs'] and c['HostConfig']['NetworkMode']=='none' and not c['HostConfig']['PortBindings']
            assert c['State']['Status']=='created' or state['prestart']
            if not state['prestart']:assert c['State']['StartedAt']=='0001-01-01T00:00:00Z'
            for v in c['Mounts']:
                assert not v['RW'] or Path(v['Source']).is_relative_to(S) or Path(v['Source']).parent.parent==R/'storage/hybrid/a2-tooling'
            state['prestart']=True
        return result
    m.subprocess.run=observed
    try:result=m.target_php([str(R/'tests/Architecture/Runtime/SourceExpressionAvailability/driver.php'),'--'+mode,str(F)],S,readonly_inputs=[F] if readonly else [])
    finally:m.subprocess.run=original
    (O/(label+'.stdout')).write_text(result.stdout);(O/(label+'.stderr')).write_text(result.stderr)
    invocation=Path(next(c['argv'][c['argv'].index('-f')+1] for c in commands if 'create' in c['argv'])).parent
    for n in ['cleanup.json','before-inspect.json','after-inspect.json','execution.json','rendered-config.json']:(O/(label+'-'+n)).write_bytes((invocation/n).read_bytes())
    after=inventory()
    (O/(label+'-receipt.json')).write_text(json.dumps({'commands':commands,'pre_start_validated':state['prestart'],'readonly_fixture':readonly,'fixture_unchanged':before==after,'exit':result.returncode,'files':len(after),'helper_sha256':sha(helper)},indent=2)+'\n')
    assert result.returncode==0,result.stdout+result.stderr
    if readonly:assert before==after
    print(mode+': '+result.stdout)
for n,h in pins['source_files'].items():assert sha(R/n)==h,n
(O/'source-preservation.json').write_text(json.dumps({'freeze_sha256':sha(freeze),'source_files':pins['source_files'],'current_sources_and_fixture_match':all(sha(R/n)==h and sha(F/n)==h for n,h in pins['source_files'].items()),'scratch':str(S)},indent=2)+'\n')

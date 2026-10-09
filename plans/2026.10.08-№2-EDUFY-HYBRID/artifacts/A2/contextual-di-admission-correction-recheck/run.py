from pathlib import Path
import hashlib, importlib.util, json, subprocess
ROOT=Path('/home/vostrikov/projects/edufy'); OUT=Path(__file__).resolve().parent
SCRATCH=ROOT/'storage/hybrid/contextual-di-admission-correction-recheck'
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
helper=ROOT/'scripts/hybrid/artifacts.py'
assert sha(helper)=='50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431'
spec=importlib.util.spec_from_file_location('independent_recheck_helper',helper);m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
original=subprocess.run; commands=[];validated=False; invocation=None
def observed(argv,*args,**kwargs):
    global validated,invocation
    if 'create' in argv: assert validated
    result=original(argv,*args,**kwargs)
    commands.append({'argv':argv,'exit_code':result.returncode})
    if argv[-4:]==['config','--format','json','--no-interpolate']:
        cfg=json.loads(result.stdout); assert set(cfg['services'])=={'tooling'}
        s=cfg['services']['tooling'];assert s['image']=='sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
        assert s['read_only'] is True and s['network_mode']=='none' and not s.get('ports') and s['tmpfs']==['/tmp:mode=1777']
        invocation=Path(argv[argv.index('-f')+1]).parent
        for v in s['volumes']:
            assert v['type']=='bind'
            assert v.get('read_only') or Path(v['source']) in {SCRATCH,invocation/'composer-home',invocation/'composer-cache'}
        assert s['volumes'][0]['source']==str(ROOT) and s['volumes'][0]['read_only']
        (OUT/'precreate-isolation.json').write_text(json.dumps(cfg,ensure_ascii=False,indent=2)+'\n');validated=True
    return result
m.subprocess.run=observed
try:
    result=m.target_php([str(OUT/'probe.php')],SCRATCH,{})
    (OUT/'target.stdout').write_text(result.stdout);(OUT/'target.stderr').write_text(result.stderr)
    parsed=json.loads(result.stdout) if result.returncode==0 else None
    cleanup=json.loads((invocation/'cleanup.json').read_text());assert cleanup['absent'] and cleanup['compose_down_exit']==0
    receipt={'helper_sha256':sha(helper),'exit_code':result.returncode,'result':parsed,'commands':commands,'invocation':str(invocation.relative_to(ROOT)),'cleanup':cleanup,'invocation_hashes':{str(p.relative_to(ROOT)):sha(p) for p in sorted(invocation.iterdir()) if p.is_file()},'scratch_files':[str(p.relative_to(SCRATCH)) for p in SCRATCH.rglob('*') if p.is_file()]}
    assert receipt['scratch_files']==[]
    (OUT/'target-receipt.json').write_text(json.dumps(receipt,ensure_ascii=False,indent=2)+'\n')
    assert result.returncode==0,result.stderr
    assert parsed['php']=='8.5.8' and parsed['case_count']==20
    print(json.dumps({'exit_code':0,'cases':parsed['case_count'],'invocation':receipt['invocation'],'cleanup':cleanup}))
finally:m.subprocess.run=original

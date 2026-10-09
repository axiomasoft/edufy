from pathlib import Path
import hashlib,importlib.util,json,subprocess,sys
R=Path('/home/vostrikov/projects/edufy');O=Path(__file__).resolve().parent;S=R/'storage/hybrid/contextual-di-runtime-correctness-fix';F=S/'fixture';helper=R/'scripts/hybrid/artifacts.py';sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
assert sha(helper)=='50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431'
spec=importlib.util.spec_from_file_location('independent_runtime_review_helper',helper);m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
original=subprocess.run;commands=[];rendered=None;container=None;prestart=False

def observed(argv,*args,**kw):
 global rendered,container,prestart
 if 'create' in argv:assert rendered is not None
 if argv[:2]==['docker','start']:assert prestart
 r=original(argv,*args,**kw);commands.append({'argv':argv,'exit':r.returncode,'stdout':r.stdout,'stderr':r.stderr})
 if 'config' in argv and '--format' in argv:
  rendered=json.loads(r.stdout);s=rendered['services']['tooling'];assert set(rendered['services'])=={'tooling'} and s['read_only'] and s['network_mode']=='none' and not s.get('ports') and s['image']=='sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
  for v in s['volumes']:
   assert v.get('read_only') or Path(v['source']).is_relative_to(S) or Path(v['source']).parent.parent==R/'storage/hybrid/a2-tooling'
  assert not frozen or any(v['source']==str(F) and v['read_only'] for v in s['volumes'])
  (O/(sys.argv[1]+'-precreate-isolation.json')).write_text(json.dumps(rendered,indent=2)+'\n')
 if argv[:2]==['docker','inspect'] and r.returncode==0:
  obj=json.loads(r.stdout)[0];container=obj['Id'];assert obj['HostConfig']['ReadonlyRootfs'] and obj['HostConfig']['NetworkMode']=='none' and not obj['HostConfig']['PortBindings']
  assert obj['State']['Status']=='created' or prestart
  for mount in obj['Mounts']:
   assert not mount['RW'] or Path(mount['Source']).is_relative_to(S) or Path(mount['Source']).parent.parent==R/'storage/hybrid/a2-tooling'
  prestart=True
 return r
m.subprocess.run=observed
try:
 name=sys.argv[1]; frozen=len(sys.argv)>2 and sys.argv[2]=='--reuse-fixture'; argv=[str(O/'probe.php')]+(['--reuse-fixture'] if frozen else []); result=m.target_php(argv,S,readonly_inputs=[F] if frozen else []);(O/(name+'.stdout')).write_text(result.stdout);(O/(name+'.stderr')).write_text(result.stderr)
 (O/(name+'-receipt.json')).write_text(json.dumps({'helper_sha256':sha(helper),'exit':result.returncode,'commands':commands,'container':container,'pre_start_validated':prestart},ensure_ascii=False,indent=2)+'\n')
 inv=Path(next(row['argv'][row['argv'].index('-f')+1] for row in commands if 'create' in row['argv'])).parent
 for filename in ['cleanup.json','before-inspect.json','after-inspect.json','execution.json','rendered-config.json']:(O/(name+'-'+filename)).write_bytes((inv/filename).read_bytes())
 before=json.loads((O/'prepared-inputs.json').read_text())['immutable_fixture_inventory'] if frozen else None;after={p.relative_to(S).as_posix():sha(p) for p in F.rglob('*') if p.is_file()};assert not frozen or before==after
 (O/(name+'-immutable-after.json')).write_text(json.dumps({'files_unchanged':True,'file_count':len(after),'inventory_sha256':hashlib.sha256(json.dumps(after,sort_keys=True).encode()).hexdigest()},indent=2)+'\n')
 print(result.stdout)
 assert result.returncode==0,result.stderr
finally:m.subprocess.run=original

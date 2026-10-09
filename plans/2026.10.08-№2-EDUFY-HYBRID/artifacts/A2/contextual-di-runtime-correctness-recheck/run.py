from pathlib import Path
import importlib.util,json,hashlib,subprocess,sys
R=Path('/home/vostrikov/projects/edufy');O=Path(__file__).resolve().parent;S=R/'storage/hybrid/contextual-di-runtime-correctness-recheck';F=S/'fixture';sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest();H=R/'scripts/hybrid/artifacts.py'
assert sha(H)=='50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431'
before=json.loads((O/'prepared-inputs.json').read_text());assert all(sha(R/p)==h and sha(F/p)==h for p,h in before['source_hashes'].items())
for p,h in before['immutable_fixture_inventory'].items():assert sha(S/p)==h
spec=importlib.util.spec_from_file_location('bounded_recheck_actual_helper',H);m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
original=m.subprocess.run;commands=[];rendered=None;prestart=False;container=None;name=sys.argv[1]
def observed(argv,*args,**kwargs):
 global rendered,prestart,container
 if 'create' in argv:assert rendered is not None
 if argv[:2]==['docker','start']:assert prestart and argv[-1]==container
 result=original(argv,*args,**kwargs);commands.append({'argv':argv,'exit':result.returncode,'stdout':result.stdout,'stderr':result.stderr})
 if 'config' in argv and '--format' in argv and result.returncode==0:
  rendered=json.loads(result.stdout);assert set(rendered['services'])=={'tooling'}
  service=rendered['services']['tooling'];assert service['read_only'] and service['network_mode']=='none' and service['image']=='sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad' and not service.get('ports')
  assert any(v['source']==str(F) and v['read_only'] for v in service['volumes'])
  for mount in service['volumes']:
   if not mount.get('read_only'):assert Path(mount['source'])==S or Path(mount['source']).parent.parent==R/'storage/hybrid/a2-tooling'
  (O/(name+'-precreate-isolation.json')).write_text(json.dumps(rendered,indent=2)+'\n')
 if argv[:2]==['docker','inspect'] and result.returncode==0:
  obj=json.loads(result.stdout)[0];assert obj['HostConfig']['ReadonlyRootfs'] and obj['HostConfig']['NetworkMode']=='none' and not obj['HostConfig']['PortBindings']
  assert set(obj['NetworkSettings']['Networks'])=={'none'} and not any(obj['NetworkSettings'].get('Ports',{}).values())
  assert any(v['Source']==str(F) and not v['RW'] for v in obj['Mounts'])
  for mount in obj['Mounts']:
   if mount['RW']:assert Path(mount['Source'])==S or Path(mount['Source']).parent.parent==R/'storage/hybrid/a2-tooling'
  if obj['State']['Status']=='created':container=obj['Id'];prestart=True
 return result
m.subprocess.run=observed
result=None
try:
 result=m.target_php([str(O/('author-replay.php' if name=='author-replay' else 'source-witness.php' if name=='source-witness' else 'probe.php')),'--reuse-fixture'],S,readonly_inputs=[F])
finally:
 m.subprocess.run=original
 if commands:
  (O/(name+'-commands.json')).write_text(json.dumps(commands,indent=2)+'\n')
  inv=Path(next(x['argv'][x['argv'].index('-f')+1] for x in commands if 'create' in x['argv'])).parent
  for p in ['cleanup.json','before-inspect.json','after-inspect.json','execution.json','rendered-config.json','image-inspect.json']:
   if (inv/p).exists():(O/(name+'-'+p)).write_bytes((inv/p).read_bytes())
  actual={p.relative_to(S).as_posix():sha(p) for p in F.rglob('*') if p.is_file()};assert actual==before['immutable_fixture_inventory']
  assert all(sha(R/p)==h for p,h in before['source_hashes'].items())
  (O/(name+'-immutable-after.json')).write_text(json.dumps({'files_unchanged':True,'count':len(actual),'inventory_sha256':hashlib.sha256(json.dumps(actual,sort_keys=True).encode()).hexdigest()},indent=2)+'\n')
 if result:
  (O/(name+'.stdout')).write_text(result.stdout);(O/(name+'.stderr')).write_text(result.stderr)
  (O/(name+'-receipt.json')).write_text(json.dumps({'target_exit':result.returncode,'pre_start_validated':prestart,'container':container,'helper_sha256':sha(H)},indent=2)+'\n')
assert result is not None and result.returncode==0,result.stderr if result else 'no target'
print(result.stdout)

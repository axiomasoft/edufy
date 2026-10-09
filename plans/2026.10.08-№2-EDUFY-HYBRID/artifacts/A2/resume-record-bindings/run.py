from pathlib import Path
import hashlib,importlib.util,json,subprocess,sys
R=Path('/home/vostrikov/projects/edufy');O=Path(__file__).resolve().parent;S=R/'storage/hybrid/a2-resume-record-bindings-20261009';F=S/'fixture';helper=R/'scripts/hybrid/artifacts.py'
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
assert sha(helper)=='98b6ab326987a19922947602c199e73e1b4c0d56ac25acc6586cdcebdfc08837'
spec=importlib.util.spec_from_file_location('a2_runtime_pinned_helper',helper);m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
original=m.subprocess.run;commands=[];rendered=None;prestart=False
mode=sys.argv[1]
if mode.endswith('uncached'): F=S/'fixture-uncached'
readonly=mode.startswith('runtime'); name=sys.argv[2] if len(sys.argv)>2 else mode
before={p.relative_to(F).as_posix():sha(p) for p in F.rglob('*') if p.is_file()}
def observed(argv,*args,**kw):
 global rendered,prestart
 if 'create' in argv:assert rendered is not None
 if argv[:2]==['docker','start']:assert prestart
 result=original(argv,*args,**kw);commands.append({'argv':argv,'exit':result.returncode,'stdout':result.stdout,'stderr':result.stderr})
 if 'config' in argv and '--format' in argv:
  rendered=json.loads(result.stdout);s=rendered['services']['tooling'];assert set(rendered['services'])=={'tooling'} and s['read_only'] and s['network_mode']=='none' and not s.get('ports') and s['image']=='sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
  for mount in s['volumes']:
   assert mount.get('read_only') or Path(mount['source']).is_relative_to(S) or Path(mount['source']).parent.parent==R/'storage/hybrid/a2-tooling'
  if readonly:assert any(v['source']==str(F) and v['read_only'] for v in s['volumes'])
 if argv[:2]==['docker','inspect'] and result.returncode==0:
  obj=json.loads(result.stdout)[0];assert obj['HostConfig']['ReadonlyRootfs'] and obj['HostConfig']['NetworkMode']=='none' and not obj['HostConfig']['PortBindings']
  assert obj['State']['Status']=='created' or prestart
  for mount in obj['Mounts']:
   assert not mount['RW'] or Path(mount['Source']).is_relative_to(S) or Path(mount['Source']).parent.parent==R/'storage/hybrid/a2-tooling'
  prestart=True
 return result
m.subprocess.run=observed
try:
 result=m.target_php([str(R/'tests/Architecture/Runtime/SourceExpressionAvailability/driver.php'),'--'+mode,str(F)],S,readonly_inputs=[F] if readonly else [])
 (O/(name+'.stdout')).write_text(result.stdout);(O/(name+'.stderr')).write_text(result.stderr)
 inv=Path(next(row['argv'][row['argv'].index('-f')+1] for row in commands if 'create' in row['argv'])).parent
 for filename in ['cleanup.json','before-inspect.json','after-inspect.json','execution.json','rendered-config.json']:(O/(name+'-'+filename)).write_bytes((inv/filename).read_bytes())
 after={p.relative_to(F).as_posix():sha(p) for p in F.rglob('*') if p.is_file()}
 (O/(name+'-receipt.json')).write_text(json.dumps({'helper_sha256':sha(helper),'exit':result.returncode,'commands':commands,'pre_start_validated':prestart,'readonly_fixture':readonly,'fixture_unchanged':before==after,'files':len(after)},indent=2)+'\n')
 if readonly:assert before==after
 print(result.stdout or result.stderr[-5000:]);assert result.returncode==0,result.stderr
finally:m.subprocess.run=original

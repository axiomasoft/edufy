from pathlib import Path
import hashlib,importlib.util,json,subprocess,sys
ROOT=Path('/home/vostrikov/projects/edufy');OUT=Path(__file__).resolve().parent;SCRATCH=ROOT/'storage/hybrid/contextual-di-runtime-implementation';sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
helper=ROOT/'scripts/hybrid/artifacts.py';assert sha(helper)=='50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431'
spec=importlib.util.spec_from_file_location('runtime_impl_helper',helper);m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
original=subprocess.run;commands=[];validated=False;cleanup=[]
def observed(argv,*args,**kw):
 global validated
 if 'create' in argv or 'start' in argv: assert validated
 result=original(argv,*args,**kw);row={'argv':argv,'exit':result.returncode,'stdout':result.stdout,'stderr':result.stderr}
 if 'config' in argv and '--format' in argv:
  config=json.loads(result.stdout);s=config['services']['tooling'];assert set(config['services'])=={'tooling'} and s['image']=='sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad' and s['read_only'] and s['network_mode']=='none' and not s.get('ports')
  for v in s['volumes']:
   assert v.get('read_only') or Path(v['source']).is_relative_to(SCRATCH) or Path(v['source']).parent.parent==ROOT/'storage/hybrid/a2-tooling'
  validated=True
 commands.append(row)
 if argv[-1:] == ['down']:
  q=original(argv[:-1]+['ps','-a','-q'],env=kw['env'],text=True,capture_output=True);assert q.returncode==0 and not q.stdout.strip();cleanup.append({'argv':argv[:-1]+['ps','-a','-q'],'exit':q.returncode,'stdout':q.stdout,'resources_absent':True})
 return result
m.subprocess.run=observed
name=sys.argv[1] if len(sys.argv)>1 else 'iteration1'
command=[str(OUT/'probe.php')] if len(sys.argv)<3 else sys.argv[2:]
try:
 readonly=[SCRATCH/'fixture'/p for p in ('vendor','app/Runtime','bootstrap','tests/Unit/Runtime','Modules','runtime','architecture','receipt.json')] if '--reuse-fixture' in command else []
 if command[0].endswith('/files-probe.php'): readonly=[SCRATCH/'files-stage-accepted']
 r=m.target_php(command,SCRATCH,readonly_inputs=readonly)
 (OUT/(name+'.stdout')).write_text(r.stdout);(OUT/(name+'.stderr')).write_text(r.stderr)
 (OUT/(name+'-receipt.json')).write_text(json.dumps({'helper_sha256':sha(helper),'command':command,'exit':r.returncode,'commands':commands,'cleanup':cleanup},ensure_ascii=False,indent=2)+'\n')
 print(json.dumps({'exit':r.returncode,'stdout':r.stdout[-1800:],'stderr':r.stderr[-3000:],'cleanup':cleanup}))
 raise SystemExit(r.returncode)
finally:m.subprocess.run=original

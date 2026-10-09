from pathlib import Path
import hashlib, importlib.util, json, os, subprocess
ROOT=Path('/home/vostrikov/projects/edufy');OUT=Path(__file__).resolve().parent;SCRATCH=ROOT/'storage/hybrid/contextual-di-admission-correction/probes'
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
helper=ROOT/'scripts/hybrid/artifacts.py';before=sha(helper)
spec=importlib.util.spec_from_file_location('correction_guarded_helper',helper);m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
original=subprocess.run;commands=[];validated=False;cleanup=[]
def observed(argv,*a,**kw):
 global validated
 if 'up' in argv:assert validated
 r=original(argv,*a,**kw);item={'argv':argv,'exit_code':r.returncode}
 if argv[-3:]==['config','--format','json']:
  config=json.loads(r.stdout);assert set(config['services'])=={'tooling'};s=config['services']['tooling']
  assert s['image']=='sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad' and s['read_only'] is True and s['network_mode']=='none' and not s.get('ports') and s['tmpfs']==['/tmp:mode=1777']
  for v in s['volumes']:
   assert v['type']=='bind' and Path(v['source']).is_relative_to(ROOT)
   assert v.get('read_only') or v['source']==str(SCRATCH) or Path(v['source']).parent==ROOT/'storage/hybrid/a2-tooling'
  item['effective_config']=config;validated=True
 commands.append(item)
 if argv[-1:] == ['down']:
  q=original(argv[:-1]+['ps','-a','-q'],env=kw['env'],text=True,capture_output=True);assert q.returncode==0 and q.stdout.strip()==''
  cleanup.append({'argv':argv[:-1]+['ps','-a','-q'],'exit_code':q.returncode,'stdout':q.stdout,'stderr':q.stderr,'resources_absent':True})
 return r
m.subprocess.run=observed
try:
 result=m.target_php([str(OUT/'probe.php')],SCRATCH,{})
 (OUT/'target.stdout').write_text(result.stdout);(OUT/'target.stderr').write_text(result.stderr)
 parsed=json.loads(result.stdout) if result.returncode==0 else None
 receipt={'requested_php_argv':[str(OUT/'probe.php')],'exit_code':result.returncode,'helper_sha256':before,'helper_unchanged':before==sha(helper),'probe_sha256':sha(OUT/'probe.php'),'commands':commands,'cleanup':cleanup,'result':parsed}
 (OUT/'target-receipt.json').write_text(json.dumps(receipt,ensure_ascii=False,indent=2)+'\n')
 print(json.dumps({'exit_code':result.returncode,'case_count':parsed['case_count'] if parsed else None,'cleanup':cleanup}))
 raise SystemExit(result.returncode)
finally:m.subprocess.run=original

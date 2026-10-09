from pathlib import Path
import hashlib,importlib.util,json,subprocess
ROOT=Path('/home/vostrikov/projects/edufy');OUT=Path(__file__).resolve().parent
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
helper=ROOT/'scripts/hybrid/artifacts.py';before=sha(helper)
spec=importlib.util.spec_from_file_location('ndr_target',helper);m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
scratch=ROOT/'storage/hybrid/contextual-di-admission-detail/probes';records=[];original_run=subprocess.run;isolated=False
def capture(*args,**kwargs):
 global isolated
 argv=args[0]
 if 'up' in argv:assert isolated,'effective isolation must be validated before target execution'
 result=original_run(*args,**kwargs);record={'argv':argv,'exit_code':result.returncode}
 if argv[-3:]==['config','--format','json']:
  config=json.loads(result.stdout);assert set(config['services'])=={'tooling'}
  svc=config['services']['tooling'];assert svc['image']=='sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
  assert svc['network_mode']=='none' and svc['read_only'] is True and not svc.get('ports') and svc.get('tmpfs')==['/tmp:mode=1777']
  for v in svc['volumes']:assert v['type']=='bind' and Path(v['source']).is_relative_to(ROOT) and (v.get('read_only') or v['source']==str(scratch) or Path(v['source']).parent==ROOT/'storage/hybrid/a2-tooling')
  record['effective_isolation']={'image':svc['image'],'services':['tooling'],'network_mode':svc['network_mode'],'read_only':svc['read_only'],'ports':svc.get('ports',[]),'volumes':svc['volumes'],'tmpfs':svc['tmpfs'],'database_service':False};isolated=True
 records.append(record);return result
m.subprocess.run=capture
try:
 result=m.target_php([str(OUT/'named-probe.php')],scratch,{})
 (OUT/'named-target.stdout').write_text(result.stdout);(OUT/'named-target.stderr').write_text(result.stderr)
 receipt={'helper_sha256':before,'helper_unchanged':before==sha(helper),'runner_sha256':sha(OUT/'named-probe.php'),'requested_php_argv':[str(OUT/'named-probe.php')],'exit_code':result.returncode,'commands':records,'result':json.loads(result.stdout) if result.returncode==0 else None}
 (OUT/'named-target-receipt.json').write_text(json.dumps(receipt,ensure_ascii=False,indent=2)+'\n')
 print(json.dumps({'exit_code':result.returncode,'case_count':receipt['result']['case_count'] if receipt['result'] else None,'cleanup_exit':records[-1]['exit_code']}))
 raise SystemExit(result.returncode)
finally:m.subprocess.run=original_run

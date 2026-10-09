from pathlib import Path
import hashlib,importlib.util,json,subprocess
ROOT=Path('/home/vostrikov/projects/edufy'); OUT=Path(__file__).resolve().parent
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
helper=ROOT/'scripts/hybrid/artifacts.py'; before=sha(helper)
spec=importlib.util.spec_from_file_location('nd_correction_target',helper);m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
scratch=ROOT/'storage/hybrid/notifications-detail-correction/probes';scratch.mkdir(parents=True,exist_ok=True)
records=[]; original_run=subprocess.run; isolated=False
# Capture actual argv/exit. Existing helper validates canonical mounts and always owned down.
def capture(*args,**kwargs):
 global isolated
 argv=args[0]
 if 'up' in argv:assert isolated,'must inspect effective config before probe'
 result=original_run(*args,**kwargs);record={'argv':argv,'exit_code':result.returncode}
 if argv[-3:]==['config','--format','json']:
  config=json.loads(result.stdout);assert set(config['services'])=={'tooling'}
  service=config['services']['tooling'];assert service['image']=='sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
  assert service['network_mode']=='none' and service['read_only'] is True and not service.get('ports')
  assert all(v['type']=='bind' and Path(v['source']).is_relative_to(ROOT) and (v.get('read_only') or v['source']==str(scratch) or Path(v['source']).name.startswith('invocation-')) for v in service['volumes'])
  record['effective_isolation']={'image':service['image'],'services':['tooling'],'network_mode':service['network_mode'],'read_only':service['read_only'],'ports':service.get('ports',[]),'volumes':service['volumes'],'tmpfs':service.get('tmpfs'),'database_service':False};isolated=True
 records.append(record);return result
m.subprocess.run=capture
try:
 result=m.target_php([str(OUT/'signature-probe.php')],scratch,{})
 (OUT/'target.stdout').write_text(result.stdout);(OUT/'target.stderr').write_text(result.stderr)
 receipt={'helper':'scripts/hybrid/artifacts.py::target_php','helper_sha256':before,'helper_unchanged':sha(helper)==before,'runner':str((OUT/'signature-probe.php').relative_to(ROOT)),'runner_sha256':sha(OUT/'signature-probe.php'),'requested_php_argv':[str(OUT/'signature-probe.php')],'exit_code':result.returncode,'commands':records,'result':json.loads(result.stdout) if result.returncode==0 else None,'owner_boot_or_business_proof':False}
 (OUT/'target-receipt.json').write_text(json.dumps(receipt,ensure_ascii=False,indent=2)+'\n')
 print(json.dumps({'exit_code':result.returncode,'helper_unchanged':receipt['helper_unchanged'],'case_count':receipt['result']['case_count'] if receipt['result'] else None,'cleanup_exit':records[-1]['exit_code']}))
 raise SystemExit(result.returncode)
finally:m.subprocess.run=original_run

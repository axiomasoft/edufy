#!/usr/bin/env python3
"""Independent target probes, readonly checkout/network none/no DB."""
import hashlib
import importlib.util
import json
from pathlib import Path
ROOT=Path(__file__).resolve().parents[5]
OUT=Path(__file__).resolve().parent
spec=importlib.util.spec_from_file_location('academy_recheck_api',ROOT/'scripts/hybrid/artifacts.py')
api=importlib.util.module_from_spec(spec)
spec.loader.exec_module(api)
probes={
 'parameter':OUT/'parameter-probe.php',
 'original-build':OUT.parent/'academy-detail-review/build-probe.php',
 'actual-topology':OUT.parent/'academy-detail/topology-probe.php',
}
receipts=[]
for name,probe in probes.items():
 scratch=ROOT/'storage/hybrid/academy-detail-recheck'/name
 scratch.mkdir(parents=True,exist_ok=True)
 result=api.target_php([str(probe)],scratch)
 (OUT/(name+'.stdout')).write_text(result.stdout)
 (OUT/(name+'.stderr')).write_text(result.stderr)
 receipt={'name':name,'exit_code':result.returncode,'command':['target_php',[str(probe)],str(scratch)],'runner_sha256':hashlib.sha256(probe.read_bytes()).hexdigest(),'helper_sha256':hashlib.sha256((ROOT/'scripts/hybrid/artifacts.py').read_bytes()).hexdigest(),'stdout_sha256':hashlib.sha256(result.stdout.encode()).hexdigest(),'stderr_sha256':hashlib.sha256(result.stderr.encode()).hexdigest(),'checkout':'readonly','network':'none','database':False,'owner_implementation_acceptance':False}
 receipts.append(receipt)
 (OUT/'target-receipts.json').write_text(json.dumps(receipts,indent=2)+'\n')
 assert result.returncode==0, name+': target failed'
 data=json.loads(result.stdout)
 if name=='parameter':
  assert len(data['cases'])==21 and data['foreign_autoload_attempts']==[] and data['closure_effects']==data['DB']==0
 elif name=='original-build':
  assert data['cases']['make']['admissions']==1 and data['cases']['make']['foreign_autoload_attempts']==[]
  assert data['cases']['build']['admissions']==0 and data['cases']['build']['foreign_autoload_attempts']==['SchoolOrg\\Contracts\\ScheduleSource']
 else:
  assert data['business_callback_instances']==63 and len(data['transitions'])==18 and len(data['creations'])==3 and data['callbacks_executed']==0
 print(json.dumps({'name':name,'exit_code':result.returncode,'status':'PASS_bounded_detail_evidence','runner_sha256':receipt['runner_sha256']}))

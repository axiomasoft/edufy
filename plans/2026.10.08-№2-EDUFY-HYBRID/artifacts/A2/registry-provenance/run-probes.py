from pathlib import Path
import hashlib,json,subprocess,sys
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).resolve().parent
assert Path.cwd().resolve()==ROOT
assert subprocess.check_output(['git','rev-parse','--show-toplevel'],text=True).strip()==str(ROOT)
sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import target_php
mode=sys.argv[1];assert mode in ['host','target']
owned=ROOT/'storage/hybrid/registry-provenance';runs={}
inputs=[ROOT/'scripts/hybrid/test-registry-provenance.php',ROOT/'scripts/hybrid/test-kernel.php',ROOT/'packages/kernel/src/KernelServiceProvider.php',ROOT/'packages/kernel/src/Lifecycle/LocalRetentionReaderRegistry.php',ROOT/'packages/kernel/src/Platform/Infrastructure/Tenancy/TenantSqlOwnerExemptionRegistry.php',ROOT/'app/Runtime/CompositionTrace.php',ROOT/'docker/compose.hybrid-tooling.yaml',ROOT/'scripts/hybrid/artifacts.py',Path(__file__).resolve()]
for runtime in ['files','school']:
 for role in ['http','worker','scheduler','console']:
  command=[str(ROOT/'scripts/hybrid/test-registry-provenance.php'),role,'unused',runtime]
  before=set((ROOT/'storage/hybrid/a2-tooling').glob('invocation-*'))
  result=subprocess.run(['php']+command,text=True,capture_output=True) if mode=='host' else target_php(command,owned)
  entry={'argv':result.args,'exit':result.returncode,'stdout':result.stdout,'stderr':result.stderr}
  if mode=='target':
   added=set((ROOT/'storage/hybrid/a2-tooling').glob('invocation-*'))-before
   assert len(added)==1;invocation=added.pop()
   entry['compose_override']=(invocation/'compose.json').read_text();entry['cleanup']=(invocation/'cleanup.log').read_text()
   entry['isolation']={'network':'none','readonly':True,'image':'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad','writable_root':str(owned.relative_to(ROOT)),'ports':[]}
  (OUT/f'{mode}-{runtime}-{role}.json').write_text(json.dumps(entry,indent=2)+'\n')
  if result.returncode or result.stderr:raise RuntimeError(f'{runtime}-{role}: {entry}')
  entry['proof']=json.loads(result.stdout)
  assert entry['proof']['status']=='PASS' and all(v==0 for v in entry['proof']['effects'].values())
  runs[f'{runtime}-{role}']=entry
  print(json.dumps({'mode':mode,'runtime':runtime,'role':role,'checks':entry['proof']['assertions'],'effects':entry['proof']['effects']}),flush=True)
command=[str(ROOT/'scripts/hybrid/test-kernel.php')]
before=set((ROOT/'storage/hybrid/a2-tooling').glob('invocation-*'))
result=subprocess.run(['php']+command,text=True,capture_output=True) if mode=='host' else target_php(command,owned)
assert result.returncode==0 and not result.stderr
runs['kernel']={'argv':result.args,'exit':result.returncode,'stdout':result.stdout,'stderr':result.stderr}
if mode=='target':
 added=set((ROOT/'storage/hybrid/a2-tooling').glob('invocation-*'))-before
 assert len(added)==1;invocation=added.pop();runs['kernel']['cleanup']=(invocation/'cleanup.log').read_text();runs['kernel']['compose_override']=(invocation/'compose.json').read_text()
receipt={'mode':mode,'runs':runs,'source_sha256':{str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in inputs},'source_status':'pending','final_runtime_matrix':'not_run'}
(OUT/(mode+'-receipt.json')).write_text(json.dumps(receipt,indent=2)+'\n')

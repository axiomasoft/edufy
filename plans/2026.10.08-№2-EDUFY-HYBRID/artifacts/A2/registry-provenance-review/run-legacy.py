from pathlib import Path
import json,sys,subprocess,hashlib
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).resolve().parent
assert Path.cwd().resolve()==ROOT
sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import target_php
mode=sys.argv[1];assert mode in ['host','target']
inputs=[OUT/'old-files-wrapper.php',ROOT/'Modules/Files/tests/a2-composition.php',ROOT/'scripts/hybrid/test-tenancy-kernel.php',ROOT/'packages/kernel/src/KernelServiceProvider.php']+[ROOT/'packages/contracts/files/src'/f'{name}.php' for name in ['AttachmentKind','FileVisibility','ScanStatus','FileData','AttachableVisibility']]
receipt={'mode':mode,'runs':{},'scope':'legacy in-memory regression; compatibility wrapper preloads exact five moved declarations; fresh positive owner authority lives in separate primary runtime probes','source_sha256':{str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in inputs}}
for name,argv in [('old-files-original',[str(ROOT/'Modules/Files/tests/a2-composition.php'),'--registration-only']),('old-files-wrapper',[str(OUT/'old-files-wrapper.php'),'--registration-only']),('tenancy',[str(ROOT/'scripts/hybrid/test-tenancy-kernel.php')])]:
 before=set((ROOT/'storage/hybrid/a2-tooling').glob('invocation-*'))
 result=subprocess.run(['php']+argv,text=True,capture_output=True) if mode=='host' else target_php(argv,ROOT/'storage/hybrid/registry-provenance-review')
 row={'argv':result.args,'exit':result.returncode,'stdout':result.stdout,'stderr':result.stderr}
 if mode=='target':
  added=set((ROOT/'storage/hybrid/a2-tooling').glob('invocation-*'))-before
  assert len(added)==1;invocation=added.pop();row['cleanup']=(invocation/'cleanup.log').read_text();row['compose_override']=(invocation/'compose.json').read_text()
 if name=='old-files-original':assert result.returncode!=0 and 'Files\\Contracts\\FileData' in result.stdout+result.stderr
 else:
  assert result.returncode==0 and not result.stderr;proof=json.loads(result.stdout);assert proof['status']=='PASS';row['proof']=proof
 receipt['runs'][name]=row
 print(json.dumps({'name':name,'mode':mode,'exit':result.returncode,'assertions':row.get('proof',{}).get('assertions'),'original_failure_expected':name=='old-files-original'}),flush=True)
(OUT/(mode+'-legacy-receipt.json')).write_text(json.dumps(receipt,indent=2)+'\n')

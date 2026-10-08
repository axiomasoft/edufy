from pathlib import Path
import hashlib,json,subprocess,sys
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).resolve().parent
assert Path.cwd().resolve()==ROOT
sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import target_php
mode=sys.argv[1];assert mode in ['host','target']
receipt={'mode':mode,'runs':{},'parser_authority':'actual private production Kernel parser through test ReflectionMethod adapter','source_sha256':{str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in [ROOT/'packages/kernel/src/KernelServiceProvider.php',OUT/'witness-parser.php',OUT/'parser-proof.php',OUT/'adversarial-proof.php',Path(__file__).resolve()]}}
for name in ['parser-proof','adversarial-proof']:
 dest=ROOT/'storage/hybrid/registry-provenance-review'/name;dest.mkdir(exist_ok=True)
 argv=[str(OUT/(name+'.php')),str(dest)]
 if name=='adversarial-proof':argv.append(str(OUT/'witness-parser.php'))
 before=set((ROOT/'storage/hybrid/a2-tooling').glob('invocation-*'))
 result=subprocess.run(['php']+argv,text=True,capture_output=True) if mode=='host' else target_php(argv,dest)
 row={'argv':result.args,'exit':result.returncode,'stderr':result.stderr,'stdout':result.stdout}
 if mode=='target':
  added=set((ROOT/'storage/hybrid/a2-tooling').glob('invocation-*'))-before
  assert len(added)==1;invocation=added.pop();row['cleanup']=(invocation/'cleanup.log').read_text();row['compose_override']=(invocation/'compose.json').read_text()
  row['isolation']={'image':'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad','network':'none','readonly':True,'ports':[],'bounded_writable':str(dest.relative_to(ROOT))}
 assert result.returncode==0 and not result.stderr,row
 proof=json.loads(result.stdout);row['proof']=proof
 if name=='parser-proof':assert proof['count']==77 and all(v=='PASS' for v in proof['checks'].values())
 else:assert len(proof['cases'])==42 and all(v['expected_met'] for v in proof['cases'].values()) and proof['foreign_autoload_calls']==0 and len(proof['reflection'])==2 and all(v['expected_met'] for v in proof['reflection'].values())
 receipt['runs'][name]=row
 print(json.dumps({'mode':mode,'name':name,'checks':proof.get('count',len(proof.get('cases',{})))}),flush=True)
(OUT/(mode+'-production-parser-receipt.json')).write_text(json.dumps(receipt,indent=2)+'\n')

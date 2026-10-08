from pathlib import Path
import hashlib,json,sys
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent
sys.path.insert(0,str(ROOT/'scripts/hybrid'))
from artifacts import target_php
cases=[(role,'')for role in ['http','worker','scheduler','console']]
if len(sys.argv)>1:cases=[(sys.argv[1][7:],'')]if sys.argv[1].startswith('--role=')else[('http',sys.argv[1])]
receipts=[]
for role,mutation in cases:
 argv=[str(OUT/'adversarial-probe.php'),role]+([mutation]if mutation else[])
 result=target_php(argv,OUT)
 receipt={'role':role,'mutation':mutation,'literal_php_argv':argv,'exit':result.returncode,'stdout':result.stdout,'stderr':result.stderr,
          'image':'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad',
          'isolation':'target_php validates resolved project-only mounts/read_only/network none/no ports before owned start',
          'runner_sha256':hashlib.sha256((OUT/'adversarial-probe.php').read_bytes()).hexdigest()}
 receipts.append(receipt)
 (OUT/f"adversarial-{role}{('-'+mutation)if mutation else''}.log").write_text(result.stdout+result.stderr)
 print(json.dumps({'role':role,'mutation':mutation,'exit':result.returncode,'stdout':result.stdout,'stderr':result.stderr[-2000:]}))
 if result.returncode:break
name=('adversarial-role-checks.json'if len(cases)>1 else'role-'+cases[0][0]+'.json')if not cases[0][1]else'mutation-'+cases[0][1]+'.json'
(OUT/name).write_text(json.dumps(receipts,indent=2)+'\n')
if any(r['exit']for r in receipts):raise SystemExit(1)

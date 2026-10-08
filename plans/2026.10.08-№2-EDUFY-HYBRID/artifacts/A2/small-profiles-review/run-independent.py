from pathlib import Path
import sys,json,hashlib
ROOT=Path(__file__).resolve().parents[5]
OUT=Path(__file__).resolve().parent
sys.path.insert(0,str(ROOT/'scripts/hybrid'))
from artifacts import target_php
receipts=[]
for runtime,role in [('learning','http'),('learning','console'),('public','http'),('public','worker'),('public','console'),('admin','http'),('admin','console')]:
    args=[str(OUT/('callbacks.php' if runtime=='public' else 'probe.php')),runtime,role]
    result=target_php(args,OUT)
    log=OUT/f'independent-{runtime}-{role}.log'
    log.write_text(result.stdout+result.stderr)
    receipts.append({'runtime':runtime,'process':role,'argv':args,'exit':result.returncode,'log_sha256':hashlib.sha256(log.read_bytes()).hexdigest(),'stdout':result.stdout,'stderr':result.stderr})
    print(runtime,role,result.returncode)
(OUT/'independent-target-receipts.json').write_text(json.dumps({'target_image':'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad','roles':receipts},indent=2)+'\n')
if not all(r['exit']==0 for r in receipts): raise SystemExit(1)

from pathlib import Path
import json,sys
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent;sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import target_php
receipts=[]
for role in ['http','worker','scheduler','console']:
 args=[str(OUT/'probe.php'),role];r=target_php(args,OUT);(OUT/('probe-'+role+'.log')).write_text(r.stdout+r.stderr);receipts.append({'literal_php_argv':args,'exit':r.returncode,'stdout':r.stdout,'stderr':r.stderr});print(r.stdout+r.stderr,end='')
 if r.returncode:break
(OUT/'target-checks.json').write_text(json.dumps({'status':'bounded_declaration_owner_probes_source_pending','checks':receipts},indent=2)+'\n')
raise SystemExit(receipts[-1]['exit'])

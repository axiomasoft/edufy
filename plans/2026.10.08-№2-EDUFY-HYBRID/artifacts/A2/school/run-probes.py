from pathlib import Path
import json,sys,subprocess
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent;sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import target_php
subprocess.run([sys.executable,str(OUT/'prepare-probe.py')],check=True)
receipts=[]
for role in ['http','worker','scheduler','console']:
 args=[str(OUT/'probe.php'),role];r=target_php(args,OUT);(OUT/('probe-'+role+'.log')).write_text(r.stdout+r.stderr);receipts.append({'literal_php_argv':args,'exit':r.returncode,'stdout':r.stdout,'stderr':r.stderr});print(r.stdout+r.stderr,end='')
 if r.returncode:raise SystemExit(r.returncode)
args=[str(OUT/'probe.php'),'http','foreign-interface-gap'];r=target_php(args,OUT);receipts.append({'literal_php_argv':args,'exit':r.returncode,'stdout':r.stdout,'stderr':r.stderr,'disposition':'known pending foreign-interface autoload gap, not positive admission'});(OUT/'foreign-interface-gap.json').write_text(json.dumps(receipts[-1],indent=2)+'\n');print(r.stdout+r.stderr,end='')
(OUT/'target-checks.json').write_text(json.dumps({'toolchain_image':'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad','scope':'bounded_owner_provider_and_callbacks_not_full_source_gate','checks':receipts},indent=2)+'\n')

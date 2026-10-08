from pathlib import Path
import json,sys,subprocess
ROOT=Path(__file__).resolve().parents[5];sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import target_php
out=Path(__file__).resolve().parent
subprocess.run([sys.executable,str(out/'prepare-probe.py')],check=True)
checks=[]
for role in ['http','console','worker','scheduler']:
 command=[str(out/'probe.php'),role];r=target_php(command,out);(out/('probe-'+role+'.log')).write_text(r.stdout+r.stderr);checks.append({'literal_php_argv':command,'exit':r.returncode});print(r.stdout+r.stderr,end='')
 if r.returncode:raise SystemExit(r.returncode)
r=target_php([str(out/'lint.php')],out);(out/'lint.log').write_text(r.stdout+r.stderr);checks.append({'literal_php_argv':[str(out/'lint.php')],'exit':r.returncode});print(r.stdout+r.stderr,end='')
if r.returncode:raise SystemExit(r.returncode)
subprocess.run([sys.executable,str(out/'negative-probes.py')],check=True)
(out/'target-checks.json').write_text(json.dumps({'toolchain':'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad','checks':checks},indent=2)+'\n')

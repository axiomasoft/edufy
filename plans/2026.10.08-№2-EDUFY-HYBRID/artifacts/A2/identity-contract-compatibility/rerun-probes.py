from pathlib import Path
import sys,json,hashlib
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).resolve().parent
sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import target_php
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
checks=json.loads((OUT/'initial-target-checks.json').read_text())
for role in ['http','worker','scheduler','console']:
 argv=[str(OUT/'probe.php'),role];r=target_php(argv,OUT);(OUT/('probe-'+role+'.log')).write_text(r.stdout+r.stderr);checks.append({'name':'probe-'+role,'literal_php_argv':argv,'exit':r.returncode,'log_sha256':sha(OUT/('probe-'+role+'.log'))});print(role,r.returncode,r.stdout[-1200:],r.stderr[-1200:]);(OUT/'target-checks.json').write_text(json.dumps(checks,indent=2)+'\n');assert r.returncode==0
baseline=json.loads((OUT/'baseline.json').read_text())
for key,path in [('contracts_sha256','architecture/manifests/contracts.json'),('composer_sha256','composer.json'),('composer_lock_sha256','composer.lock'),('kernel_sha256','architecture/manifests/kernel.json'),('identity_fragment_sha256','architecture/composition/identity.json')]:assert baseline[key]==sha(ROOT/path)
(OUT/'evidence-index.json').write_text(json.dumps({'status':'bounded_identity_compatibility_passed_source_pending','sources':baseline,'evidence':{p.name:sha(p) for p in OUT.iterdir() if p.is_file() and p.name!='evidence-index.json'}},indent=2)+'\n')

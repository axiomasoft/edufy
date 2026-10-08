from pathlib import Path
import sys,json,hashlib
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent
sys.path.insert(0,str(ROOT/'scripts/hybrid'))
from artifacts import target_php
import argparse
p=argparse.ArgumentParser();p.add_argument('file');p.add_argument('args',nargs='*');opts=p.parse_args()
result=target_php([str(OUT/opts.file),*opts.args],ROOT/'storage/hybrid/academy-implementation-review')
base=Path(opts.file).stem+'-'+('-'.join(opts.args) or 'default')
attempt=1
while (OUT/(base+'-attempt-'+str(attempt)+'.receipt.json')).exists():attempt+=1
tag=base+'-attempt-'+str(attempt)
(OUT/(tag+'.stdout')).write_text(result.stdout);(OUT/(tag+'.stderr')).write_text(result.stderr)
receipt={'command':[str(OUT/opts.file),*opts.args],'exit':result.returncode,'runner_sha256':hashlib.sha256((OUT/opts.file).read_bytes()).hexdigest(),'helper_sha256':hashlib.sha256((ROOT/'scripts/hybrid/artifacts.py').read_bytes()).hexdigest(),'readonly_checkout':True,'network':'none','ports':[],'database':False,'writable':'storage/hybrid/academy-implementation-review','stdout_sha256':hashlib.sha256(result.stdout.encode()).hexdigest(),'stderr_sha256':hashlib.sha256(result.stderr.encode()).hexdigest()}
(OUT/(tag+'.receipt.json')).write_text(json.dumps(receipt,indent=2)+'\n');print(json.dumps(receipt));print(result.stdout[-3000:]);print(result.stderr[-3000:]);sys.exit(result.returncode)

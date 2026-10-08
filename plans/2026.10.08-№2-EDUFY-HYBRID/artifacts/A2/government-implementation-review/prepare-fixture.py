from pathlib import Path
import hashlib,json,shutil,sys
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent
sys.path.insert(0,str(ROOT/'scripts/hybrid'))
from artifacts import invoke_projection
STAGE=ROOT/'storage/hybrid/government-implementation-review/probe-tree'
if STAGE.exists():shutil.rmtree(STAGE)
STAGE.mkdir(parents=True)
def put(path):
 dest=STAGE/path.relative_to(ROOT);dest.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(path,dest)
def tree(path):
 for p in sorted(path.rglob('*')):
  if p.is_file() and not p.is_symlink() and not {'tests','.git','__pycache__'}&set(p.relative_to(path).parts):put(p)
tree(ROOT/'Modules/Government');tree(ROOT/'app/Runtime');tree(ROOT/'bootstrap')
for p in ['config/auth.php','config/az-guard.php']:put(ROOT/p)
for entry in json.loads((ROOT/'architecture/manifests/kernel.json').read_text())['files']:put(ROOT/entry['source']['path'])
for entry in json.loads((ROOT/'architecture/manifests/contracts.json').read_text())['contracts']:
 if 'government' in entry['consumers']:put(ROOT/entry['source']['path'])
classmap=sorted(p.relative_to(STAGE).as_posix()for p in STAGE.rglob('*.php'))
request={'runtime':'government','revision':'government-worktree-source-gate-pending','lock':'composer.lock','composer_json':'composer.json',
 'roots':['laravel/framework','opis/json-schema','axioma-studio/azguard-core','axioma-studio/azguard-context'],
 'satisfiers':{},'autoload':{'classmap':classmap},'suffix':'A2Government'}
(STAGE/'request.json').write_text(json.dumps(request,indent=2)+'\n')
plan=invoke_projection('plan',STAGE/'request.json',STAGE,None,'target')
(OUT/'composer-plan.json').write_text(json.dumps(plan,indent=2)+'\n')
for package in plan['packages']:tree(ROOT/'vendor'/package['name'])
for mode in ['finalize','inspect']:
 result=invoke_projection(mode,STAGE/'projection.json',STAGE,None,'target')
 (OUT/('composer-'+mode+'.json')).write_text(json.dumps(result,indent=2)+'\n')
(STAGE/'storage/framework/views').mkdir(parents=True)
receipt={'status':'actual_fresh_Government_Composer_projection_bounded_source_gate_pending','stage':STAGE.relative_to(ROOT).as_posix(),
 'roots':request['roots'],'packages':[p['name']for p in plan['packages']],
 'lock_sha256':hashlib.sha256((ROOT/'composer.lock').read_bytes()).hexdigest(),
 'files':{p.relative_to(STAGE).as_posix():hashlib.sha256(p.read_bytes()).hexdigest()for p in sorted(STAGE.rglob('*'))if p.is_file()}}
(OUT/'probe-tree-receipt.json').write_text(json.dumps(receipt,indent=2)+'\n')
print(json.dumps({'status':receipt['status'],'files':len(receipt['files']),'packages':len(receipt['packages'])}))

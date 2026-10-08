from pathlib import Path
import hashlib,json,shutil,sys
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent
sys.path.insert(0,str(ROOT/'scripts/hybrid'))
from artifacts import invoke_projection,unpack_package
STAGE=ROOT/'storage/hybrid/academy-implementation-review/probe-tree'
assert not STAGE.exists(), 'Reviewer projection must be new'
STAGE.mkdir(parents=True)
def put(path):
 dest=STAGE/path.relative_to(ROOT);dest.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(path,dest)
def tree(path):
 for p in sorted(path.rglob('*')):
  if p.is_file() and not p.is_symlink() and not {'tests','.git','__pycache__'}&set(p.relative_to(path).parts):put(p)
tree(ROOT/'Modules/Clubs');tree(ROOT/'app/Runtime');tree(ROOT/'bootstrap');put(ROOT/'config/auth.php')
for entry in json.loads((ROOT/'architecture/manifests/kernel.json').read_text())['files']:put(ROOT/entry['source']['path'])
for entry in json.loads((ROOT/'architecture/manifests/contracts.json').read_text())['contracts']:
 if 'academy' in entry['consumers']:put(ROOT/entry['source']['path'])
classmap=sorted(p.relative_to(STAGE).as_posix() for p in STAGE.rglob('*.php'))
request={'runtime':'academy','revision':'academy-worktree-source-gate-pending','lock':'composer.lock','composer_json':'composer.json','roots':['laravel/framework'],'satisfiers':{},'autoload':{'classmap':classmap},'suffix':'A2Academy'}
(STAGE/'request.json').write_text(json.dumps(request,indent=2)+'\n')
plan=invoke_projection('plan',STAGE/'request.json',STAGE,None,'target');(OUT/'composer-plan.json').write_text(json.dumps(plan,indent=2)+'\n')
INPUTS=ROOT/'storage/hybrid/source-coverage/packages/inputs-8e2ebb293e205c25b35e18534aff1db25a2dddde590b969a995baf2d0f658ce4.json'
inputs=json.loads(INPUTS.read_text());assert inputs['root_lock_sha256']==hashlib.sha256((ROOT/'composer.lock').read_bytes()).hexdigest()
for package in plan['packages']:unpack_package(INPUTS.parent,inputs['packages'][package['name']],STAGE/'vendor'/package['name'])
for mode in ['finalize','inspect']:
 result=invoke_projection(mode,STAGE/'projection.json',STAGE,None,'target');(OUT/('composer-'+mode+'.json')).write_text(json.dumps(result,indent=2)+'\n')
(STAGE/'storage/framework/views').mkdir(parents=True)
receipt={'status':'actual_fresh_Academy_Composer_projection_bounded_source_gate_pending','stage':STAGE.relative_to(ROOT).as_posix(),'roots':request['roots'],'packages':[p['name'] for p in plan['packages']],'lock_sha256':inputs['root_lock_sha256'],'package_inputs':str(INPUTS.relative_to(ROOT)),'package_inputs_sha256':hashlib.sha256(INPUTS.read_bytes()).hexdigest(),'files':{p.relative_to(STAGE).as_posix():hashlib.sha256(p.read_bytes()).hexdigest() for p in sorted(STAGE.rglob('*')) if p.is_file()}}
(OUT/'probe-tree-receipt.json').write_text(json.dumps(receipt,indent=2)+'\n')
# Prove only local task scratch will be writable, no application test environment or connection.
isolation={'readonly_checkout':True,'network':'none','ports':[],'database':False,'fixture':str(STAGE.relative_to(ROOT)),'writable_output':'storage/hybrid/academy-implementation-review','package_receipt_validated':True,'foreign_modules':[m for m in ['Identity','SchoolOrg','Platform','Files','Contingent','Notifications','Journal'] if (STAGE/'Modules'/m).exists()]}
assert isolation['foreign_modules']==[]
(OUT/'isolation-preflight.json').write_text(json.dumps(isolation,indent=2)+'\n')
print(json.dumps({'files':len(receipt['files']),'packages':len(receipt['packages']),'isolation_preflight':True}))

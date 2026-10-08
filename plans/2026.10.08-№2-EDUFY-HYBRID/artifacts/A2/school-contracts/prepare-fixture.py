from pathlib import Path
import json,shutil,hashlib,sys
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).resolve().parent
sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import invoke_projection
stage=ROOT/'storage/hybrid/school-contracts/probe-tree';stage.parent.mkdir(parents=True,exist_ok=True)
if stage.exists():shutil.rmtree(stage)
stage.mkdir()
def put(src):
 dst=stage/src.relative_to(ROOT);dst.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(src,dst)
def tree(src):
 for p in src.rglob('*'):
  if p.is_file() and not p.is_symlink() and not {'tests','.git','__pycache__'}&set(p.relative_to(src).parts):put(p)
modules=['SchoolOrg','Contingent','Timetable','Journal','Analytics']
for module in modules:tree(ROOT/'Modules'/module)
tree(ROOT/'app/Runtime')
for x in json.loads((ROOT/'architecture/manifests/kernel.json').read_text())['files']:put(ROOT/x['source']['path'])
for x in json.loads((ROOT/'architecture/manifests/contracts.json').read_text())['contracts']:
 if 'school' in x['consumers']:put(ROOT/x['source']['path'])
put(ROOT/'bootstrap/runtime.php');put(ROOT/'config/az-guard.php')
classmap=sorted(p.relative_to(stage).as_posix() for p in stage.rglob('*.php') if '/src/' in p.as_posix() or '/app/Runtime/' in p.as_posix() or '/database/factories/' in p.as_posix())
request={'runtime':'school','revision':'cf9f99867c2b81fe2bac60c9e0cea69dffff14b0','lock':'composer.lock','composer_json':'composer.json','roots':['laravel/framework','axioma-studio/azguard-core','axioma-studio/azguard-context'],'satisfiers':{},'autoload':{'classmap':classmap},'suffix':'A2SchoolContracts'}
(stage/'request.json').write_text(json.dumps(request,indent=2)+'\n')
plan=invoke_projection('plan',stage/'request.json',stage,None,'target');(OUT/'composer-plan.json').write_text(json.dumps(plan,indent=2)+'\n')
for package in plan['packages']:tree(ROOT/'vendor'/package['name'])
final=invoke_projection('finalize',stage/'projection.json',stage,None,'target');(OUT/'composer-finalize.json').write_text(json.dumps(final,indent=2)+'\n')
inspection=invoke_projection('inspect',stage/'projection.json',stage,None,'target');(OUT/'composer-inspect.json').write_text(json.dumps(inspection,indent=2)+'\n')
(stage/'storage/framework/views').mkdir(parents=True)
receipt={'status':'generated_fixture_not_production_artifact_source_pending','stage_path':stage.relative_to(ROOT).as_posix(),'revision_is_baseline_only':True,'composer_metadata':'fresh plan/finalize; exact locked technical roots; no copied vendor/composer metadata','packages':[x['name'] for x in plan['packages']],'files':{p.relative_to(stage).as_posix():hashlib.sha256(p.read_bytes()).hexdigest() for p in stage.rglob('*') if p.is_file()},'foreign_modules_absent':sorted(p.name for p in (stage/'Modules').iterdir())==sorted(modules)}
(OUT/'probe-tree-receipt.json').write_text(json.dumps(receipt,ensure_ascii=False,indent=2)+'\n')
print(json.dumps({'status':receipt['status'],'files':len(receipt['files']),'packages':len(plan['packages'])}))

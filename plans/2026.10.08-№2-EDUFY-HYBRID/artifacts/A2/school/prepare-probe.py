from pathlib import Path
import json,os,shutil,hashlib
ROOT=Path(__file__).resolve().parents[5];output=Path(__file__).resolve().parent;stage=ROOT/'storage/hybrid/school-owner/probe-tree'
if stage.exists():shutil.rmtree(stage)
stage.mkdir()
def put(src):
 dst=stage/src.relative_to(ROOT);dst.parent.mkdir(parents=True,exist_ok=True);
 shutil.copyfile(src,dst)
def tree(src):
 for p in src.rglob('*'):
  if p.is_file() and not p.is_symlink() and not {'tests','.git','__pycache__'}&set(p.relative_to(src).parts):put(p)
modules=['SchoolOrg','Contingent','Timetable','Journal','Analytics']
for module in modules:tree(ROOT/'Modules'/module)
tree(ROOT/'app/Runtime')
kernel=json.loads((ROOT/'architecture/manifests/kernel.json').read_text());contracts=json.loads((ROOT/'architecture/manifests/contracts.json').read_text())['contracts']
for x in kernel['files']:put(ROOT/x['source']['path'])
for x in contracts:
 if 'school' in x['consumers']:put(ROOT/x['source']['path'])
put(ROOT/'bootstrap/runtime.php');put(ROOT/'config/az-guard.php')
allowed=[]
for p in json.loads((ROOT/'architecture/manifests/packages.json').read_text())['packages']:
 if 'school' in p['consumer_profiles'] and p['lock_group']=='packages' and p['availability']=='installed':
  allowed.append(p['composer_name']);tree(ROOT/'vendor'/p['composer_name'])
for p in ['ClassLoader.php','InstalledVersions.php','installed.php']:put(ROOT/'vendor/composer'/p)
(stage/'composer.json').write_text(json.dumps({'name':'edufy/school-owner-probe','autoload':{'psr-4':{module+'\\':'Modules/'+module+'/src/' for module in modules}}}))
(stage/'storage').mkdir();(stage/'storage/framework/views').mkdir(parents=True)
(output/'probe-tree-receipt.json').write_text(json.dumps({'status':'bounded_owner_provider_probe_not_production_artifact','stage_path':stage.relative_to(ROOT).as_posix(),'source_method':'copies exact admitted packages/owner/kernel/runtime, tests excluded','packages':allowed,'files':{p.relative_to(stage).as_posix():hashlib.sha256(p.read_bytes()).hexdigest() for p in stage.rglob('*') if p.is_file()},'foreign_modules_absent':not any(p.name not in modules for p in (stage/'Modules').iterdir())},ensure_ascii=False,indent=2)+'\n')
print(json.dumps({'status':'prepared_bounded_probe','files':len([p for p in stage.rglob('*') if p.is_file()]),'packages':len(allowed)}))

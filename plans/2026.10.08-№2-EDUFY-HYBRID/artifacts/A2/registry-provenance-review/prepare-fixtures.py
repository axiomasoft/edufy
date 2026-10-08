from pathlib import Path
import hashlib,json,shutil,sys,subprocess
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).resolve().parent
assert Path.cwd().resolve()==ROOT
assert subprocess.check_output(['git','rev-parse','--show-toplevel'],text=True).strip()==str(ROOT)
sys.path.insert(0,str(ROOT/'scripts/hybrid'))
from artifacts import invoke_projection
for runtime,modules,roots in [('files',['Files'],['laravel/framework']),('school',['SchoolOrg','Contingent','Timetable','Journal','Analytics'],['laravel/framework','axioma-studio/azguard-core','axioma-studio/azguard-context'])]:
 stage=ROOT/'storage/hybrid/registry-provenance-review'/runtime
 if stage.exists():shutil.rmtree(stage)
 stage.mkdir(parents=True)
 def put(source):
  dest=stage/source.relative_to(ROOT);dest.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(source,dest)
 def tree(source):
  for path in source.rglob('*'):
   if path.is_file() and not path.is_symlink() and not {'tests','.git','__pycache__'}&set(path.relative_to(source).parts):put(path)
 for module in modules:tree(ROOT/'Modules'/module)
 tree(ROOT/'app/Runtime');put(ROOT/'bootstrap/runtime.php')
 for entry in json.loads((ROOT/'architecture/manifests/kernel.json').read_text())['files']:put(ROOT/entry['source']['path'])
 exports=[]
 for entry in json.loads((ROOT/'architecture/manifests/contracts.json').read_text())['contracts']:
  if runtime in entry['consumers']:put(ROOT/entry['source']['path']);exports.append(entry)
 if runtime=='school':put(ROOT/'config/az-guard.php')
 if runtime=='files':
  for fixture in (OUT/'fixtures').glob('*.php'):
   shutil.copyfile(fixture,stage/'Modules/Files/src'/('RegistryCaptureProvider.php' if fixture.name=='CaptureProvider.php' else fixture.name))
 (stage/'runtime').mkdir();(stage/'runtime/contracts.json').write_text(json.dumps({'contracts':exports},indent=2)+'\n')
 classmap=sorted(p.relative_to(stage).as_posix() for p in stage.rglob('*.php') if '/src/' in p.as_posix() or '/app/Runtime/' in p.as_posix() or '/database/factories/' in p.as_posix())
 request={'runtime':runtime,'revision':'registry-current-worktree-uncommitted','lock':'composer.lock','composer_json':'composer.json','roots':roots,'satisfiers':{},'autoload':{'classmap':classmap},'suffix':'A2Registry'+runtime}
 (stage/'request.json').write_text(json.dumps(request,indent=2)+'\n')
 plan=invoke_projection('plan',stage/'request.json',stage,None,'target');(OUT/(runtime+'-composer-plan.json')).write_text(json.dumps(plan,indent=2)+'\n')
 for package in plan['packages']:tree(ROOT/'vendor'/package['name'])
 final=invoke_projection('finalize',stage/'projection.json',stage,None,'target');(OUT/(runtime+'-composer-finalize.json')).write_text(json.dumps(final,indent=2)+'\n')
 inspected=invoke_projection('inspect',stage/'projection.json',stage,None,'target');(OUT/(runtime+'-composer-inspect.json')).write_text(json.dumps(inspected,indent=2)+'\n')
 (stage/'storage/framework/views').mkdir(parents=True)
 records={};capabilities={}
 for fragment in ['framework','kernel',runtime]:
  doc=json.loads((ROOT/'architecture/composition'/f'{fragment}.json').read_text());records.update({r['id']:r for r in doc['records']});capabilities.update(doc.get('capabilities',{}))
 for record in records.values():
  source=record.get('source',{});physical=stage/source.get('path','absent')
  if physical.is_file():source['sha256']=hashlib.sha256(physical.read_bytes()).hexdigest()
 providers=[r['target'] for r in records.values() if r['kind']=='provider']
 composition={'records':records,'capabilities':capabilities,'profiles':{runtime:{'modules':modules,'processes':{role:{'providers':providers,'records':[r['id'] for r in records.values() if role in r['processes'] and r['disposition'] in ['active','pending_capability']]} for role in ['http','worker','scheduler','console']}}}}
 (stage/'runtime/composition.json').write_text(json.dumps(composition,indent=2)+'\n')
 inventory={p.relative_to(stage).as_posix():hashlib.sha256(p.read_bytes()).hexdigest() for p in stage.rglob('*') if p.is_file()}
 receipt={'status':'bounded_current_worktree_fixture_source_pending','runtime':runtime,'stage':str(stage.relative_to(ROOT)),'head_baseline':subprocess.check_output(['git','rev-parse','HEAD'],text=True).strip(),'head_is_source_pin':False,'modules':modules,'packages':[p['name'] for p in plan['packages']],'files':inventory,'inert_test_sources':['Modules/Files/src/RegistryCaptureProvider.php','Modules/Files/src/RegistryBadDependency.php','Modules/Files/src/RegistryLoaderTamper.php','Modules/Files/src/RegistryNestedLoader.php','Modules/Files/src/RegistryPreloadedForeign.php'] if runtime=='files' else [],'composer':'fresh target plan/finalize/inspect; no root vendor metadata/autoloader fallback'}
 (OUT/(runtime+'-fixture-receipt.json')).write_text(json.dumps(receipt,indent=2)+'\n');(stage/'fixture-receipt.json').write_text(json.dumps(receipt,indent=2)+'\n')
 print(json.dumps({'runtime':runtime,'files':len(inventory),'packages':len(plan['packages']),'status':receipt['status']}),flush=True)

(stage.parent/'files'/'ReviewSourceAlias.php').symlink_to('Modules/Files/src/FilesServiceProvider.php')

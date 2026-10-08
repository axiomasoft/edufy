from pathlib import Path
import sys,json,hashlib,shutil,subprocess
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).resolve().parent
sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import target_php
STAGE=ROOT/'storage/hybrid/identity-contract-compatibility/probe-tree'
assert not STAGE.exists(),'Unique review stage already exists; inspect before replacing'
STAGE.mkdir(parents=True)
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
checks=[]
contracts=json.loads((ROOT/'architecture/manifests/contracts.json').read_text())['contracts']
kernel=json.loads((ROOT/'architecture/manifests/kernel.json').read_text())['files']
new=[c for c in contracts if c['owner']=='school'];assert len(new)==7
for c in new:
 assert not (ROOT/c['original_source']['path']).exists()
 assert sha(ROOT/c['source']['path'])==c['source']['sha256']==c['original_source']['sha256']
 assert c['wire_ready'] is False
baseline={'contracts_sha256':sha(ROOT/'architecture/manifests/contracts.json'),'composer_sha256':sha(ROOT/'composer.json'),'composer_lock_sha256':sha(ROOT/'composer.lock'),'kernel_sha256':sha(ROOT/'architecture/manifests/kernel.json'),'identity_fragment_sha256':sha(ROOT/'architecture/composition/identity.json'),'new_exports':new}
(OUT/'baseline.json').write_text(json.dumps(baseline,indent=2)+'\n')
def put(p):
 dst=STAGE/p.relative_to(ROOT);dst.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(p,dst)
def tree(p):
 for f in p.rglob('*'):
  if f.is_file() and not f.is_symlink() and not {'tests','.git','__pycache__'}&set(f.relative_to(p).parts):put(f)
tree(ROOT/'Modules/Identity');tree(ROOT/'app/Runtime')
for c in kernel:put(ROOT/c['source']['path'])
exports=[c for c in contracts if 'identity' in c['consumers']]
for c in exports:put(ROOT/c['source']['path'])
for p in ['bootstrap/runtime.php','config/az-guard.php']:put(ROOT/p)
(STAGE/'storage/framework/views').mkdir(parents=True)
work=STAGE/'.build-inputs';work.mkdir()
for name in ['composer.json','composer.lock']:shutil.copyfile(ROOT/name,work/('original-'+name))
classmap=sorted({p.relative_to(STAGE).as_posix() for p in (STAGE/'Modules/Identity/src').rglob('*.php')}|{p.relative_to(STAGE).as_posix() for p in (STAGE/'Modules/Identity/database/factories').rglob('*.php')}|{p.relative_to(STAGE).as_posix() for p in (STAGE/'app/Runtime').rglob('*.php')}|{c['source']['path'] for c in kernel}|{c['source']['path'] for c in exports})
request={'runtime':'identity','revision':subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip(),'lock':(work/'original-composer.lock').relative_to(ROOT).as_posix(),'composer_json':(work/'original-composer.json').relative_to(ROOT).as_posix(),'roots':['laravel/framework','axioma-studio/azguard-core','axioma-studio/azguard-context'],'satisfiers':{},'autoload':{'classmap':classmap},'suffix':'IdentityContractCompatibility20261008'}
(work/'input.json').write_text(json.dumps(request,indent=2)+'\n');shutil.copyfile(work/'input.json',OUT/'projection-input.json')
def run(name,argv,writable):
 r=target_php([str(a) for a in argv],writable);(OUT/(name+'.log')).write_text(r.stdout+r.stderr)
 checks.append({'name':name,'literal_php_argv':[str(a) for a in argv],'exit':r.returncode,'log_sha256':sha(OUT/(name+'.log'))});print(name,r.returncode,r.stdout[-800:],r.stderr[-1000:])
 (OUT/'target-checks.json').write_text(json.dumps(checks,indent=2)+'\n');assert r.returncode==0,name
 return r
script=ROOT/'scripts/hybrid/composer-projection.php'
run('projection-plan',[script,'--mode','plan','--project',ROOT,'--input',work/'input.json','--output',work,'--composer','/usr/bin/composer'],work)
projection=json.loads((work/'projection.json').read_text());admitted={p['composer_name'] for p in json.loads((ROOT/'architecture/manifests/packages.json').read_text())['packages'] if 'identity' in p['consumer_profiles'] and p['availability']=='installed'}
for package in projection['packages']:
 assert package['name'] in admitted;tree(ROOT/'vendor'/package['name'])
for name in ['composer.json','composer.lock']:shutil.copyfile(work/name,STAGE/name)
run('projection-finalize',[script,'--mode','finalize','--project',ROOT,'--input',work/'projection.json','--output',STAGE,'--composer','/usr/bin/composer'],STAGE)
inspection=run('projection-inspect',[script,'--mode','inspect','--project',ROOT,'--input',work/'projection.json','--output',STAGE,'--composer','/usr/bin/composer'],STAGE)
actual=json.loads(inspection.stdout);(OUT/'composer-inspection.json').write_text(json.dumps(actual,indent=2)+'\n')
for c in exports:assert actual['classmap'][c['class']]==c['source']['path']
for cls in ['SchoolOrg\\SchoolOrgServiceProvider','Contingent\\ContingentServiceProvider','Government\\GovernmentServiceProvider','Platform\\PlatformServiceProvider','AiCore\\AiCoreServiceProvider','Chatom\\Contracts\\Chatable']:assert cls not in actual['classmap']
assert {p.name for p in (STAGE/'Modules').iterdir()}=={'Identity'}
(OUT/'probe-tree-receipt.json').write_text(json.dumps({'status':'regenerated_authoritative_identity_fixture_not_final_artifact','stage_path':STAGE.relative_to(ROOT).as_posix(),'packages':[p['name'] for p in projection['packages']],'files':{p.relative_to(STAGE).as_posix():sha(p) for p in STAGE.rglob('*') if p.is_file()}},indent=2)+'\n')
original=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/identity/probe.php';text=original.read_text();start=text.index("require $stage.'/vendor/composer/ClassLoader.php';");end=text.index("require $stage.'/bootstrap/runtime.php';")
text=text[:start]+"$loader = require $stage.'/vendor/autoload.php';\nif (!$loader->isClassMapAuthoritative()) { throw new LogicException('Expected fresh authoritative loader.'); }\n"+text[end:]
text=text.replace("$stage = __DIR__.'/probe-tree';","$stage = $repository.'/storage/hybrid/identity-contract-compatibility/probe-tree';")
# Preserve actual existing provider/probe body; add export path assertions before app bootstrap.
marker="$effects = ['constructor'"
insert="$exportsInitiallyLoaded = [];\nforeach (json_decode(file_get_contents($repository.'/architecture/manifests/contracts.json'), true, flags: JSON_THROW_ON_ERROR)['contracts'] as $entry) {\n    if (in_array('identity', $entry['consumers'], true) && $entry['owner'] === 'school') {\n        $class = $entry['class'];\n        $exportsInitiallyLoaded[$class] = class_exists($class, false) || interface_exists($class, false);\n        if ($exportsInitiallyLoaded[$class]) { throw new LogicException('Expected cold unloaded exported declaration: '.$class); }\n        if (realpath($loader->findFile($class)) !== realpath($stage.'/'.$entry['source']['path'])) { throw new LogicException('Wrong cold export loader path: '.$class); }\n    }\n}\n"
text=text.replace(marker,insert+marker);text+='\n'+'$compatibilityExports = [];\nforeach (json_decode(file_get_contents($repository.\'/architecture/manifests/contracts.json\'), true, flags: JSON_THROW_ON_ERROR)[\'contracts\'] as $entry) {\n    if (in_array(\'identity\', $entry[\'consumers\'], true) && $entry[\'owner\'] === \'school\') {\n        $class = $entry[\'class\'];\n        if (realpath($loader->findFile($class)) !== realpath($stage.\'/\'.$entry[\'source\'][\'path\'])) { throw new LogicException(\'Wrong export loader path: \'.$class); }\n        $reflection = new ReflectionClass($class);\n        if (realpath($reflection->getFileName()) !== realpath($stage.\'/\'.$entry[\'source\'][\'path\'])) { throw new LogicException(\'Wrong declaration path: \'.$class); }\n        $compatibilityExports[$class] = [\'source\' => $entry[\'source\'], \'actual_file\' => $reflection->getFileName(), \'wire_ready\' => $entry[\'wire_ready\'], \'initially_loaded\' => $exportsInitiallyLoaded[$class]];\n    }\n}\nfile_put_contents(__DIR__.\'/exports-\'.$role.\'.json\', json_encode($compatibilityExports, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\\n");\n';(OUT/'probe.php').write_text(text)
(OUT/'runner-adaptation.json').write_text(json.dumps({'original_probe':str(original.relative_to(ROOT)),'original_sha256':sha(original),'adapted_sha256':sha(OUT/'probe.php'),'changes':['fresh authoritative stage vendor/autoload.php replaces manual root metadata loader','stage path relocates to ignored bounded output','before-provider reflection/export source assertions added; existing actual probe body retained']},indent=2)+'\n')
for role in ['http','worker','scheduler','console']:run('probe-'+role,[OUT/'probe.php',role],OUT)
assert baseline['contracts_sha256']==sha(ROOT/'architecture/manifests/contracts.json') and baseline['composer_sha256']==sha(ROOT/'composer.json') and baseline['composer_lock_sha256']==sha(ROOT/'composer.lock') and baseline['kernel_sha256']==sha(ROOT/'architecture/manifests/kernel.json') and baseline['identity_fragment_sha256']==sha(ROOT/'architecture/composition/identity.json')
(OUT/'evidence-index.json').write_text(json.dumps({'status':'bounded_identity_compatibility_passed_source_pending','sources':baseline,'evidence':{p.name:sha(p) for p in OUT.iterdir() if p.is_file() and p.name!='evidence-index.json'}},indent=2)+'\n')

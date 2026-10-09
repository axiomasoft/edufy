#!/usr/bin/env python3
import importlib.util, json, pathlib, subprocess, sys
ROOT=pathlib.Path(__file__).resolve().parents[5]
OUT=pathlib.Path(__file__).resolve().parent
commands=[['python3','scripts/hybrid/test-composition.py'],
          ['python3','scripts/hybrid/test-source-coverage.py','--scratch-root','storage/hybrid/contextual-di-source-implementation/legacy-coverage'],
          ['python3','scripts/hybrid/test-staged-source-gate.py','--scratch-root','storage/hybrid/contextual-di-source-implementation/legacy-staged','--evidence-root',str(OUT/'legacy-staged')],
          ['php','-l','scripts/hybrid/source-di.php'],['php','-l','scripts/hybrid/source-scan.php'],
          ['git','diff','--check','--','scripts/hybrid/composition.py','scripts/hybrid/composition.schema.json','scripts/hybrid/test-composition.py','scripts/hybrid/source-scan.php','scripts/hybrid/source-coverage.py','scripts/hybrid/source-coverage.schema.json','scripts/hybrid/test-source-coverage.py','scripts/hybrid/test-staged-source-gate.py']]
results=[]
for index,command in enumerate(commands):
    result=subprocess.run(command,cwd=ROOT,capture_output=True,text=True)
    (OUT/('final-check-'+str(index)+'.stdout')).write_text(result.stdout)
    (OUT/('final-check-'+str(index)+'.stderr')).write_text(result.stderr)
    results.append({'argv':command,'exit_code':result.returncode})
    assert result.returncode==0,result.stderr
sys.path.insert(0,str(ROOT/'scripts/hybrid'))
spec=importlib.util.spec_from_file_location('edufy_source_di_target_receipt',ROOT/'scripts/hybrid/test-source-di.py')
module=importlib.util.module_from_spec(spec);sys.modules[spec.name]=module;spec.loader.exec_module(module)
writable=ROOT/'storage/hybrid/contextual-di-source-implementation/version-probe';writable.mkdir(exist_ok=True)
command=['-r',"echo json_encode(['php_version'=>PHP_VERSION,'sapi'=>PHP_SAPI,'product_class_loaded'=>class_exists('App\\\\Runtime\\\\RuntimeApplication',false)],JSON_THROW_ON_ERROR).PHP_EOL;"]
result=module.record_target(command,writable)
value=json.loads(result.stdout)
assert value['php_version']=='8.5.8' and value['product_class_loaded'] is False
(OUT/'target-version.json').write_text(json.dumps(value,indent=2)+'\n')
results.append({'argv':['target_php',*command],'exit_code':result.returncode})
(OUT/'final-commands.json').write_text(json.dumps(results,indent=2)+'\n')
print(json.dumps({'checks':len(results),'all_exit_zero':True,'target_version':value['php_version']}))

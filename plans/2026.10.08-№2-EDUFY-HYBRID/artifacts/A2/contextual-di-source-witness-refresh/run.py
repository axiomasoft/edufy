#!/usr/bin/env python3
"""Exact two-path witness refresh; actual target AST, no product startup."""
import ast
import hashlib
import importlib.util
import json
from pathlib import Path
import pprint
import shutil
import subprocess
import sys

ROOT=Path(__file__).resolve().parents[5]
OUT=Path(__file__).resolve().parent
SCRATCH=ROOT/'storage/hybrid/contextual-di-source-witness-refresh'
sys.path.insert(0,str(ROOT/'scripts/hybrid'))
import artifacts as a

LEASE=json.loads((ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/execution/A2-contextual-di-source-witness-refresh-lease.json').read_text())
for path,hash_value in {**LEASE['paths'],**LEASE['runtime_source_hashes']}.items():
    assert a.digest((ROOT/path).read_bytes())==hash_value,(path,'oldhash/freeze changed')
assert a.digest((ROOT/'scripts/hybrid/artifacts.py').read_bytes())=='50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431'

recipe_path=ROOT/'architecture/composition/runtime-di-bindings.json'
consumer_path=ROOT/'scripts/hybrid/source-di.py'
old_recipes=json.loads(recipe_path.read_bytes())
old_consumer=consumer_path.read_text()

def constants(text,name):
    tree=ast.parse(text)
    for node in tree.body:
        if isinstance(node,ast.Assign) and any(isinstance(target,ast.Name) and target.id==name for target in node.targets):
            return ast.literal_eval(node.value)
    raise AssertionError(name)

old_guards=constants(old_consumer,'_GUARD_SOURCE_HASHES')
paths=sorted(set(old_guards)|{recipe['source']['path'] for recipe in old_recipes['recipes']})
request={'root':'/app','paths':paths,'mode':'analysis'}
(SCRATCH/'request.json').write_bytes(a.canonical(request)+b'\n')
(SCRATCH/'probe.php').write_text('''<?php
$scanner=$argv[3];$request=$argv[1];$output=$argv[2];
$argv=[$scanner,'--input',$request];ob_start();require $scanner;$bytes=ob_get_clean();
if(file_put_contents($output,$bytes)!==strlen($bytes)){throw new RuntimeException('Exact scanner capture failed');}
echo json_encode(['php_version'=>PHP_VERSION,'analysis_sha256'=>hash('sha256',$bytes),'analysis_bytes'=>strlen($bytes),'product_class_loaded'=>class_exists('App\\\\Runtime\\\\RuntimeApplication',false)],JSON_THROW_ON_ERROR).PHP_EOL;
''')
command=[str(SCRATCH/'probe.php'),str(SCRATCH/'request.json'),str(SCRATCH/'analysis.json'),str(ROOT/'scripts/hybrid/source-scan.php')]
result=a.target_php(command,SCRATCH,readonly_inputs=[SCRATCH/'probe.php',SCRATCH/'request.json'])
invocation=Path(result.args[result.args.index('-f')+1]).parent
receipt=OUT/'target-invocation'/invocation.name
receipt.mkdir(parents=True,exist_ok=True)
for name in ('compose.json','rendered-config.json','commands.json','image-inspect.json','before-inspect.json','after-inspect.json','execution.json','cleanup.json','cleanup.log','absence.log'):
    shutil.copyfile(invocation/name,receipt/name)
(OUT/'target.stdout').write_text(result.stdout);(OUT/'target.stderr').write_text(result.stderr)
assert result.returncode==0,result.stderr
probe=json.loads(result.stdout);assert probe['php_version']=='8.5.8' and probe['product_class_loaded'] is False
bytes_value=(SCRATCH/'analysis.json').read_bytes();assert a.digest(bytes_value)==probe['analysis_sha256'] and len(bytes_value)==probe['analysis_bytes']
(OUT/'actual-target-analysis.json').write_bytes(bytes_value)
analysis=json.loads(bytes_value)
recipes=json.loads(json.dumps(old_recipes))
changed=[]
for recipe in recipes['recipes']:
    candidates=[row for row in analysis['di']['registrations'].values() if row['api']==recipe['api'] and row['abstract']==recipe['abstract'] and row['enclosing_symbol']==recipe['enclosing_symbol']]
    assert len(candidates)==1,recipe['id']
    row=candidates[0]
    previous=json.loads(json.dumps(recipe))
    for key in ('call_span','closure_witness'):
        recipe[key]=row[key]
    recipe['source']={'path':row['path'],'sha256':row['sha256']}
    for key in ('api','abstract','concrete_kind','concrete','enclosing_symbol','relay_sites'):
        assert row[key]==recipe[key],(recipe['id'],'semantic/relay changed',key)
    if previous!=recipe:
        assert row['path']=='app/Runtime/RuntimeApplication.php'
        changed.append(recipe['id'])
assert len(recipes['recipes'])==18 and len(changed)==4
assert sum(row['replaces'] is not None for row in recipes['recipes'])==2
assert [row['id'] for row in recipes['recipes']]==[row['id'] for row in old_recipes['recipes']]
recipe_path.write_text(json.dumps(recipes,indent=2)+'\n')
new_guards={path:a.digest((ROOT/path).read_bytes()) for path in old_guards}
assert {path for path in old_guards if new_guards[path]!=old_guards[path]}==set(LEASE['runtime_source_hashes'])
start=old_consumer.index('_GUARD_SOURCE_HASHES = ');end=old_consumer.index('\n_CONTEXT_KEY',start)
new_consumer=old_consumer[:start]+'_GUARD_SOURCE_HASHES = '+pprint.pformat(new_guards,sort_dicts=True,width=110)+old_consumer[end:]
# An AST-normalized comparison proves no consumer instruction/shape/semantic edits.
def normalized(text):
    tree=ast.parse(text)
    for node in tree.body:
        if isinstance(node,ast.Assign) and any(isinstance(target,ast.Name) and target.id=='_GUARD_SOURCE_HASHES' for target in node.targets):
            node.value=ast.Constant(value='EXACT_RUNTIME_WITNESS_HASH_MAP')
    return ast.dump(tree,include_attributes=False)
assert normalized(old_consumer)==normalized(new_consumer)
consumer_path.write_text(new_consumer)

def load(name,path):
    spec=importlib.util.spec_from_file_location(name,path);module=importlib.util.module_from_spec(spec);sys.modules[name]=module;spec.loader.exec_module(module);return module
current=load('edufy_di_witness_current',consumer_path)
previous=load('edufy_di_witness_previous',OUT/'before/scripts/hybrid/source-di.py')
current.validate_audit(analysis)
current.validate_recipes(recipes,analysis)
bridges=list(analysis['di']['guard_bridges'].values());assert len(bridges)==2
call=next(row for row in bridges if row['callee']['symbol']=='Illuminate\\Container\\Container::call')
current._verify_guards(ROOT,analysis['di'],call)
build=next(row for row in bridges if row['callee']['symbol']=='Illuminate\\Container\\Container::resolve')
assert (ROOT/build['callee']['path']).read_bytes()[slice(*build['callee']['byte_span'])]==b'$this->build($concrete)'
negative=[]
for label,callback in [('stale18recipe_witnesses',lambda:current.validate_recipes(old_recipes,analysis)),('staleguard_source_pins',lambda:previous._verify_guards(ROOT,analysis['di'],call))]:
    try:callback()
    except ValueError as error:negative.append({'case':label,'outcome':'rejected','message':str(error)})
    else:raise AssertionError('Stale pins accepted: '+label)
protected=json.loads((OUT/'protected-source-hashes.json').read_text())
assert all(a.digest((ROOT/path).read_bytes())==hash_value for path,hash_value in protected.items()),'Protected source changed'
cleanup=json.loads((receipt/'cleanup.json').read_text());assert cleanup['absent'] and cleanup['compose_down_exit']==0
before=json.loads((receipt/'before-inspect.json').read_text())[0]
assert before['HostConfig']['NetworkMode']=='none' and before['HostConfig']['ReadonlyRootfs'] is True and not before['HostConfig']['PortBindings']
assert all(not mount['RW'] for mount in before['Mounts'] if mount['Destination'] in {'/app','/app/storage/hybrid/contextual-di-source-witness-refresh/probe.php','/app/storage/hybrid/contextual-di-source-witness-refresh/request.json'})
commands=[{'argv':['target_php',*command],'exit_code':result.returncode}]
for argv in [['python3','-m','py_compile','scripts/hybrid/source-di.py'],['git','diff','--no-index','--check',str(OUT/'before/scripts/hybrid/source-di.py'),str(consumer_path)]]:
    run=subprocess.run(argv,cwd=ROOT,capture_output=True,text=True)
    commands.append({'argv':argv,'exit_code':run.returncode});assert run.returncode==0,run.stderr+run.stdout
summary={'status':'LIMITED_RUNTIME_WITNESS_REFRESH_PASS_PENDING_INDEPENDENT_REVIEW','php':probe,'changed_runtime_recipes':changed,'recipes':18,'replacements':2,'relays_schema_and_consumer_semantics_unchanged':True,'guard_sources':new_guards,'positive':'actual18 source recipes and exact controlled Container bridge joins','negatives':negative,'changed_files':{path:a.digest((ROOT/path).read_bytes()) for path in LEASE['paths']},'protected_sources_unchanged':True,'commands':commands,'cleanup':cleanup,'invocation':str(invocation.relative_to(ROOT)),'acceptance_granted':False}
(OUT/'focused-checks.json').write_text(json.dumps(summary,indent=2)+'\n')
print(json.dumps(summary))

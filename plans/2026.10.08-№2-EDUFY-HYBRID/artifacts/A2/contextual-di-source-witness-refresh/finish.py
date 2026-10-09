#!/usr/bin/env python3
"""Finish evidence from the single successful captured target invocation; no source writes."""
import ast, importlib.util, json
from pathlib import Path
import subprocess, sys
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).resolve().parent
sys.path.insert(0,str(ROOT/'scripts/hybrid'));import artifacts as a
lease=json.loads((ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/execution/A2-contextual-di-source-witness-refresh-lease.json').read_text())
analysis=json.loads((OUT/'actual-target-analysis.json').read_bytes());probe=json.loads((OUT/'target.stdout').read_text())
assert probe['php_version']=='8.5.8' and probe['product_class_loaded'] is False
assert a.digest((OUT/'actual-target-analysis.json').read_bytes())==probe['analysis_sha256']
recipes=json.loads((ROOT/'architecture/composition/runtime-di-bindings.json').read_bytes());old_recipes=json.loads((OUT/'before/architecture/composition/runtime-di-bindings.json').read_bytes())
old_consumer=(OUT/'before/scripts/hybrid/source-di.py').read_text();new_consumer=(ROOT/'scripts/hybrid/source-di.py').read_text()
def normalize(text):
 tree=ast.parse(text)
 for node in tree.body:
  if isinstance(node,ast.Assign) and any(isinstance(target,ast.Name) and target.id=='_GUARD_SOURCE_HASHES' for target in node.targets):node.value=ast.Constant(value='witness_only')
 return ast.dump(tree,include_attributes=False)
assert normalize(old_consumer)==normalize(new_consumer)
changed=[]
for old,new in zip(old_recipes['recipes'],recipes['recipes'],strict=True):
 if old!=new:
  assert new['source']['path']=='app/Runtime/RuntimeApplication.php';changed.append(new['id'])
 assert {key:val for key,val in old.items() if key not in {'source','call_span','closure_witness'}}=={key:val for key,val in new.items() if key not in {'source','call_span','closure_witness'}}
assert len(changed)==4 and len(recipes['recipes'])==18 and sum(row['replaces'] is not None for row in recipes['recipes'])==2

def load(name,path):
 spec=importlib.util.spec_from_file_location(name,path);module=importlib.util.module_from_spec(spec);sys.modules[name]=module;spec.loader.exec_module(module);return module
current=load('edufy_refresh_current',ROOT/'scripts/hybrid/source-di.py');previous=load('edufy_refresh_previous',OUT/'before/scripts/hybrid/source-di.py')
current.validate_audit(analysis);current.validate_recipes(recipes,analysis)
bridges=list(analysis['di']['guard_bridges'].values());assert len(bridges)==2
call=next(row for row in bridges if row['callee']['symbol']=='Illuminate\\Container\\Container::call');current._verify_guards(ROOT,analysis['di'],call)
build=next(row for row in bridges if row['callee']['symbol']=='Illuminate\\Container\\Container::resolve')
assert (ROOT/build['callee']['path']).read_bytes()[slice(*build['callee']['byte_span'])]==b'$this->build($concrete)'
negative=[]
for label,callback in [('stale18recipe_witnesses',lambda:current.validate_recipes(old_recipes,analysis)),('staleguard_source_pins',lambda:previous._verify_guards(ROOT,analysis['di'],call))]:
 try:callback()
 except ValueError as error:negative.append({'case':label,'outcome':'rejected','message':str(error)})
 else:raise AssertionError('Stale accepted: '+label)
protected=json.loads((OUT/'protected-source-hashes.json').read_text());assert all(a.digest((ROOT/path).read_bytes())==hash_value for path,hash_value in protected.items())
receipts=list((OUT/'target-invocation').iterdir());assert len(receipts)==1;receipt=receipts[0]
cleanup=json.loads((receipt/'cleanup.json').read_text());assert cleanup['absent'] and cleanup['compose_down_exit']==0
before=json.loads((receipt/'before-inspect.json').read_text())[0];assert before['HostConfig']['NetworkMode']=='none' and before['HostConfig']['ReadonlyRootfs'] is True and not before['HostConfig']['PortBindings']
assert all(not mount['RW'] for mount in before['Mounts'] if mount['Destination'] in {'/app','/app/storage/hybrid/contextual-di-source-witness-refresh/probe.php','/app/storage/hybrid/contextual-di-source-witness-refresh/request.json'})
commands=[]
for argv in [['python3','-m','py_compile','scripts/hybrid/source-di.py'],['git','diff','--check','--','architecture/composition/runtime-di-bindings.json','scripts/hybrid/source-di.py']]:
 result=subprocess.run(argv,cwd=ROOT,capture_output=True,text=True);commands.append({'argv':argv,'exit_code':result.returncode});assert result.returncode==0,result.stderr
for path in lease['paths']:assert all(line==line.rstrip() for line in (ROOT/path).read_text().splitlines()),path
summary={'status':'LIMITED_RUNTIME_WITNESS_REFRESH_PASS_PENDING_INDEPENDENT_REVIEW','php':probe,'changed_runtime_recipes':changed,'recipes':18,'replacements':2,'guard_sources':current._GUARD_SOURCE_HASHES,'recipe_semantics_relays_schema_unchanged':True,'consumer_semantics_unchanged':True,'positive':'actual18 source recipes and exact controlled Container call/build joins','negatives':negative,'changed_files':{path:a.digest((ROOT/path).read_bytes()) for path in lease['paths']},'protected_sources_unchanged':True,'commands':commands,'target_commands':json.loads((receipt/'commands.json').read_text()),'cleanup':cleanup,'target_invocations':1,'driver_iteration1':{'exit_code':1,'reason':'git diff --no-index --check returns1 for differing files with no whitespace output; successful target and completed witness checks retained; readonly finish used existing captured analysis'},'acceptance_granted':False}
(OUT/'focused-checks.json').write_text(json.dumps(summary,indent=2)+'\n');print(json.dumps(summary))

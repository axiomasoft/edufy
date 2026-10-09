#!/usr/bin/env python3
"""Focused exact-two-path checks; synthetic subjects never execute."""
import difflib, importlib.util, json, shutil, subprocess, sys, unittest
from pathlib import Path
sys.dont_write_bytecode=True
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).resolve().parent
SCRATCH=ROOT/'storage/hybrid/contextual-di-executable-expression-author-20261009-a47c';SCRATCH.mkdir(exist_ok=False)
sys.path.insert(0,str(ROOT/'scripts/hybrid'))
import artifacts as a
spec=importlib.util.spec_from_file_location('expression_tests',ROOT/'scripts/hybrid/test-source-di.py');t=importlib.util.module_from_spec(spec);spec.loader.exec_module(t)
c=t.c;di=t.di;t.SCRATCH=SCRATCH;t.EVIDENCE=OUT
paths=set(di._GUARD_SOURCE_HASHES)|set(di.FIELD_METADATA.values())|{di.RECIPE_PATH,'scripts/hybrid/source-di.py','scripts/hybrid/source-scan.php','scripts/hybrid/source-symbols.php','scripts/hybrid/artifacts.py','scripts/hybrid/source-di.schema.json','scripts/hybrid/runtime-di-bindings.schema.json'}
def write(name,obj): (OUT/name).write_text(json.dumps(obj,indent=2,ensure_ascii=False)+'\n')
before={p:a.digest((ROOT/p).read_bytes()) for p in sorted(paths)};write('protected-before.json',before)
invocations=[];scans=[]
def target(command,writable_root,*args,**kwargs):
    requests=[Path(v) for v in command if isinstance(v,str) and v.endswith('/request.json') and Path(v).is_relative_to(writable_root)]
    kwargs['readonly_inputs']=[*kwargs.get('readonly_inputs',[]),*requests]
    r=a.target_php(command,writable_root,*args,**kwargs)
    invocation=Path(r.args[r.args.index('-f')+1]).parent;dest=OUT/'target-invocations'/invocation.name;shutil.copytree(invocation,dest)
    pre=json.loads((dest/'before-inspect.json').read_bytes())[0];cleanup=json.loads((dest/'cleanup.json').read_bytes())
    assert pre['HostConfig']['ReadonlyRootfs'] and pre['HostConfig']['NetworkMode']=='none' and not pre['HostConfig']['PortBindings']
    assert not next(m['RW'] for m in pre['Mounts'] if m['Destination']=='/app')
    assert cleanup['absent'] and cleanup['compose_down_exit']==0
    invocations.append({'path':str(dest.relative_to(ROOT)),'php_argv':command,'exit':r.returncode,'cleanup':cleanup});write('invocations.json',invocations)
    return r
c.target_php=target
original=c._analysis
def analysis(root,**kwargs):
    result=original(root,**kwargs);fresh=result[0];dest=OUT/'scans'/root.name;dest.mkdir(parents=True,exist_ok=True)
    (dest/'analysis.json').write_bytes(a.canonical(fresh));files={}
    for p in fresh['di']['files']:
        b=(root/p).read_bytes();files[p]=a.digest(b)
        if root.name!='technical-stage':
            f=dest/'fixture'/p;f.parent.mkdir(parents=True,exist_ok=True);f.write_bytes(b)
    rows=list(fresh['di']['members'].values());write('scans-summary.json',scans+[{'subject':root.name,'files':files,'members':len(rows),'dynamic':sum(x['dispatch']=='dynamic_static' for x in rows)}]);scans.append({'subject':root.name,'files':files,'members':len(rows),'dynamic':sum(x['dispatch']=='dynamic_static' for x in rows)})
    return result
c._analysis=analysis
version=SCRATCH/'version';version.mkdir();r=target(['-r',"echo json_encode(['php'=>PHP_VERSION,'sapi'=>PHP_SAPI,'product_loaded'=>class_exists('App\\\\Runtime\\\\RuntimeApplication',false)],JSON_THROW_ON_ERROR);"],version)
assert r.returncode==0 and json.loads(r.stdout)=={'php':'8.5.8','sapi':'cli','product_loaded':False};write('target-version.json',json.loads(r.stdout))
suite=unittest.TestSuite(t.SourceDITests(name) for name in ['test_executable_expression_targets_require_finite_public_static_proof','test_exact_six_maps_and_member_join'])
with (OUT/'focused-unittest.log').open('w') as log:
    result=unittest.TextTestRunner(stream=log,verbosity=2).run(suite)
write('focused-unittest-result.json',{'tests':result.testsRun,'failures':[(str(x),msg) for x,msg in result.failures],'errors':[(str(x),msg) for x,msg in result.errors],'success':result.wasSuccessful()})
# Genuine current guard/framework/recipe stage remains independently failclosed.
stage=SCRATCH/'technical-stage';stage.mkdir();recipes=json.loads((ROOT/di.RECIPE_PATH).read_bytes());base=set(di._GUARD_SOURCE_HASHES)|set(di.FIELD_METADATA.values())|{row['source']['path'] for row in recipes['recipes']}
for p in base|{di.RECIPE_PATH}:
    dest=stage/p;dest.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/p,dest)
fresh,_,native=c._analysis(stage,php='target',scratch=SCRATCH,_include_native=True)
assert len(di.validate_recipes(recipes,fresh)['recipes'])==18
bridges=[]
for bridge in fresh['di']['guard_bridges'].values():
    if bridge['callee']['symbol'].lower().endswith('::call'):di._verify_guards(stage,fresh['di'],bridge)
    else: assert (stage/bridge['callee']['path']).read_bytes()[slice(*bridge['callee']['byte_span'])]==b'$this->build($concrete)'
    bridges.append(bridge)
assert len(bridges)==2;write('controlled-bridges.json',bridges)
audit=stage/di.AUDIT_PATH;audit.parent.mkdir(exist_ok=True);audit.write_bytes(di.audit_bytes(fresh['di']))
selected,_=c._canonical_selection(fresh,'community','console',root=stage)
try:
    di.verify_di_admission(stage,fresh,selected,recipes,_context=c._mint_context(stage,fresh,native,selected,'community','console'))
except ValueError as e:
    stage_result={'status':'RED','exception':str(e)};assert 'Unresolved dynamic static DI dispatch unavailable' in str(e)
else: raise AssertionError('Genuine technical stage must remain RED')
write('technical-stage-result.json',stage_result)
remaining=[dict(row,source_bytes=(stage/row['path']).read_bytes()[slice(*row['call_span'])].decode()) for row in fresh['di']['members'].values() if row['dispatch'] in {'dynamic_static','static_callable'}];write('technical-stage-protected-expressions.json',remaining)
old=json.loads((ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/contextual-di-source-correctness-recheck/remaining-eleven.json').read_bytes())
assert all(row in remaining for row in old);write('technical-stage-diagnostic-delta.json',{'old_count':len(old),'current_count':len(remaining),'previous_eleven_retained':True,'added':[row for row in remaining if row not in old]})
realdata=[]
for p in base:
    body=(stage/p).read_bytes()
    for literal in [b"['blade', 'php']",b"['concrete', 'shared']",b"['target_source', 'registration_source']",b"'Illuminate\\Routing\\RoutingServiceProvider::registerUrlGenerator'"]:
        pos=0
        while (pos:=body.find(literal,pos))>=0:
            span=[pos,pos+len(literal)];assert not any(row['path']==p and row['call_span']==span for row in fresh['di']['members'].values());realdata.append({'path':p,'span':span,'sha256':a.digest(body),'bytes':literal.decode()});pos+=len(literal)
assert len(realdata)>=5;write('actual-data-spans.json',realdata)
after={p:a.digest((ROOT/p).read_bytes()) for p in before};write('protected-after.json',after);assert before==after
ids=[r['cleanup']['container'] for r in invocations];r=subprocess.run(['docker','inspect',*ids],capture_output=True,text=True);write('exact-cleanup-absence.json',{'command':['docker','inspect',*ids],'exit':r.returncode,'stdout':r.stdout,'stderr':r.stderr,'ids':ids});assert r.returncode==1 and json.loads(r.stdout)==[] and all(cid in r.stderr for cid in ids)
symbols=subprocess.run(['git','show','HEAD:scripts/hybrid/source-symbols.php'],capture_output=True);assert symbols.returncode==0 and symbols.stdout==(ROOT/'scripts/hybrid/source-symbols.php').read_bytes()
for name in ['scripts/hybrid/source-di.php','scripts/hybrid/test-source-di.py']:
    snapshot=OUT/'before'/(name+'.snapshot');(OUT/(Path(name).name+'.diff')).write_text(''.join(difflib.unified_diff(snapshot.read_text().splitlines(True),(ROOT/name).read_text().splitlines(True),fromfile=name+'.before',tofile=name)))
write('check-result.json',{'focused_tests':result.testsRun,'success':result.wasSuccessful(),'target_invocations':len(invocations),'owned_ids':ids,'immutable_protected_inputs':before==after,'source_symbols_v1_equal_HEAD':True,'technical_stage':stage_result,'old_eleven_retained':True,'diagnostic_expression_count':len(remaining),'source_hashes':{p:a.digest((ROOT/p).read_bytes()) for p in ['scripts/hybrid/source-di.php','scripts/hybrid/test-source-di.py']}})
print(json.dumps({'success':result.wasSuccessful(),'target_invocations':len(invocations),'technical_stage':stage_result,'protected_expressions':len(remaining)}))
sys.exit(0 if result.wasSuccessful() else 1)

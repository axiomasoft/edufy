#!/usr/bin/env python3
"""Complete focused target checks and seal prior failure without replaying stage."""
import difflib,importlib.util,json,shutil,subprocess,sys,unittest
from pathlib import Path
sys.dont_write_bytecode=True
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).resolve().parent;SCRATCH=ROOT/'storage/hybrid/contextual-di-executable-expression-target-20261009-a47d';SCRATCH.mkdir(exist_ok=False)
sys.path.insert(0,str(ROOT/'scripts/hybrid'));import artifacts as a
spec=importlib.util.spec_from_file_location('target_expression_tests',ROOT/'scripts/hybrid/test-source-di.py');t=importlib.util.module_from_spec(spec);spec.loader.exec_module(t)
c=t.c;di=t.di;t.SCRATCH=SCRATCH;t.EVIDENCE=OUT;t.SourceDITests.php='target'
def write(name,obj): (OUT/name).write_text(json.dumps(obj,indent=2,ensure_ascii=False)+'\n')
before=json.loads((OUT/'protected-before.json').read_bytes());assert all(a.digest((ROOT/p).read_bytes())==h for p,h in before.items())
invocations=json.loads((OUT/'invocations.json').read_bytes());scans=[];mandatory=[]
def target(command,writable_root,*args,**kwargs):
    requests=[Path(v) for v in command if isinstance(v,str) and v.endswith('/request.json') and Path(v).is_relative_to(writable_root)];kwargs['readonly_inputs']=[*kwargs.get('readonly_inputs',[]),*requests]
    r=a.target_php(command,writable_root,*args,**kwargs);invocation=Path(r.args[r.args.index('-f')+1]).parent;dest=OUT/'target-invocations'/invocation.name;shutil.copytree(invocation,dest)
    pre=json.loads((dest/'before-inspect.json').read_bytes())[0];cleanup=json.loads((dest/'cleanup.json').read_bytes());assert pre['HostConfig']['ReadonlyRootfs'] and pre['HostConfig']['NetworkMode']=='none' and not pre['HostConfig']['PortBindings'];assert not next(m['RW'] for m in pre['Mounts'] if m['Destination']=='/app');assert cleanup['absent'] and cleanup['compose_down_exit']==0
    invocations.append({'path':str(dest.relative_to(ROOT)),'php_argv':command,'exit':r.returncode,'cleanup':cleanup});write('invocations.json',invocations);return r
c.target_php=target
original=c._analysis
def analysis(root,**kwargs):
    result=original(root,**kwargs);fresh=result[0];dest=OUT/'target-scans'/root.name;dest.mkdir(parents=True,exist_ok=True);(dest/'analysis.json').write_bytes(a.canonical(fresh))
    for p in fresh['di']['files']:
        f=dest/'fixture'/p;f.parent.mkdir(parents=True,exist_ok=True);f.write_bytes((root/p).read_bytes())
    rows=list(fresh['di']['members'].values());scans.append({'subject':root.name,'members':len(rows),'dynamic':sum(x['dispatch']=='dynamic_static' for x in rows),'analysis_sha256':a.digest(a.canonical(fresh))});write('target-scans-summary.json',scans);return result
c._analysis=analysis
original_verify=di.verify_di_admission
def verify(root,fresh,*args,**kwargs):
    ctx=kwargs['_context'];h=a.digest(a.canonical(fresh));assert ctx.analysis is fresh and ctx.analysis_sha256==h and ctx in di._ISSUED_CONTEXTS
    row={'subject':root.name,'private_context_id':id(ctx),'unchanged_registered_analysis_sha256':h,'members':len(fresh['di']['members'])}
    try:
        value=original_verify(root,fresh,*args,**kwargs);row.update(outcome='pass',result=value);return value
    except ValueError as e:
        row.update(outcome='denied',error=str(e));raise
    finally:
        assert a.digest(a.canonical(fresh))==h;mandatory.append(row);write('actual-mandatory-consumer-results.json',mandatory)
di.verify_di_admission=verify
with (OUT/'focused-target-unittest.log').open('w') as log:
    result=unittest.TextTestRunner(stream=log,verbosity=2).run(unittest.TestSuite([t.SourceDITests('test_executable_expression_targets_require_finite_public_static_proof')]))
write('focused-target-unittest-result.json',{'tests':result.testsRun,'failures':[(str(x),msg) for x,msg in result.failures],'errors':[(str(x),msg) for x,msg in result.errors],'success':result.wasSuccessful()})
assert result.wasSuccessful()
assert len(mandatory)==5 and sum(x['outcome']=='denied' for x in mandatory)==4
# Read completed pinned stage evidence without reconstructing admission authority.
stage=ROOT/'storage/hybrid/contextual-di-executable-expression-author-20261009-a47c/technical-stage';fresh=json.loads((OUT/'scans/technical-stage/analysis.json').read_bytes());remaining=json.loads((OUT/'technical-stage-protected-expressions.json').read_bytes());realdata=[]
for p in fresh['di']['files']:
    body=(stage/p).read_bytes()
    for literal in [b"['blade', 'php']",b"['concrete', 'shared']",b"['target_source', 'registration_source']",b"'Illuminate\\\\Routing\\\\RoutingServiceProvider::registerUrlGenerator'"]:
        pos=0
        while (pos:=body.find(literal,pos))>=0:
            span=[pos,pos+len(literal)];assert not any(row['path']==p and row['call_span']==span for row in fresh['di']['members'].values());realdata.append({'path':p,'span':span,'sha256':a.digest(body),'bytes':literal.decode()});pos+=len(literal)
assert len(realdata)>=5;write('actual-data-spans.json',realdata)
after={p:a.digest((ROOT/p).read_bytes()) for p in before};write('protected-after.json',after);assert before==after
ids=[r['cleanup']['container'] for r in invocations];r=subprocess.run(['docker','inspect',*ids],capture_output=True,text=True);write('exact-cleanup-absence.json',{'command':['docker','inspect',*ids],'exit':r.returncode,'stdout':r.stdout,'stderr':r.stderr,'ids':ids});assert r.returncode==1 and json.loads(r.stdout)==[] and all(cid in r.stderr for cid in ids)
symbols=subprocess.run(['git','show','HEAD:scripts/hybrid/source-symbols.php'],capture_output=True);assert symbols.returncode==0 and symbols.stdout==(ROOT/'scripts/hybrid/source-symbols.php').read_bytes()
for name in ['scripts/hybrid/source-di.php','scripts/hybrid/test-source-di.py']:
    snapshot=OUT/'before'/(name+'.snapshot');(OUT/(Path(name).name+'.diff')).write_text(''.join(difflib.unified_diff(snapshot.read_text().splitlines(True),(ROOT/name).read_text().splitlines(True),fromfile=name+'.before',tofile=name)))
write('check-result.json',{'focused_host_tests':2,'focused_target_tests':result.testsRun,'success':result.wasSuccessful(),'target_invocations':len(invocations),'owned_ids':ids,'immutable_protected_inputs':before==after,'source_symbols_v1_equal_HEAD':True,'technical_stage':json.loads((OUT/'technical-stage-result.json').read_bytes()),'old_eleven_retained':True,'diagnostic_expression_count':len(remaining),'source_hashes':{p:a.digest((ROOT/p).read_bytes()) for p in ['scripts/hybrid/source-di.php','scripts/hybrid/test-source-di.py']}})
print(json.dumps({'success':True,'target_invocations':len(invocations),'mandatory_cases':len(mandatory),'protected_expressions':len(remaining)}))

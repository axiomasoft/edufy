#!/usr/bin/env python3
"""Independent bounded actual scanner/consumer recheck; fixtures are never executed."""
import copy, difflib, importlib.util, json, shutil, subprocess, sys
from pathlib import Path
from unittest.mock import patch
sys.dont_write_bytecode = True
ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
SCRATCH = ROOT/'storage/hybrid/contextual-di-source-correctness-peer-20261009-bd17'
SCRATCH.mkdir(parents=True, exist_ok=False)
sys.path.insert(0, str(ROOT/'scripts/hybrid'))
import artifacts as a
import composition
spec = importlib.util.spec_from_file_location('peer_source_coverage', ROOT/'scripts/hybrid/source-coverage.py')
c = importlib.util.module_from_spec(spec); sys.modules[spec.name] = c; spec.loader.exec_module(c)
di = c.source_di
FIX = ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/contextual-di-source-correctness-fix'
terminal = json.loads((FIX/'terminal-result.json').read_bytes())
paths = set(terminal['source_hashes']) | set(di._GUARD_SOURCE_HASHES) | set(di.FIELD_METADATA.values()) | {di.RECIPE_PATH,'scripts/hybrid/source-symbols.php','scripts/hybrid/artifacts.py','scripts/hybrid/source-di.schema.json','scripts/hybrid/runtime-di-bindings.schema.json'}
before = {p:a.digest((ROOT/p).read_bytes()) for p in sorted(paths)}
assert all(before[p] == h for p,h in terminal['source_hashes'].items())
assert before['scripts/hybrid/artifacts.py'] == '50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431'
def write(name, value): (OUT/name).write_text(json.dumps(value,indent=2,ensure_ascii=False)+'\n')
write('inputs-before.json', before)
for p in terminal['source_hashes']:
    snapshot = FIX/'before'/(p+'.snapshot')
    lease = json.loads((FIX/'before/index.json').read_bytes())[p]
    assert a.digest(snapshot.read_bytes()) == lease['sha256']
    (OUT/(Path(p).name+'.reviewed.diff')).write_text(''.join(difflib.unified_diff(snapshot.read_text().splitlines(True),(ROOT/p).read_text().splitlines(True),fromfile=p+'.before',tofile=p)))
rows=[]; invocations=[]
def observe(label, fn, expected='pass', contains=None):
    try: result=fn(); outcome='pass'
    except Exception as e: result={'type':type(e).__name__,'message':str(e)}; outcome='denied' if isinstance(e,ValueError) else 'unhandled'
    row={'case':label,'outcome':outcome,'result':result,'expected':expected,'met':outcome==expected and (contains is None or contains in str(result))}
    rows.append(row);write('results.json',{'cases':rows,'invocations':invocations});return row
def target(command, writable_root, *args, **kwargs):
    requests=[Path(v) for v in command if isinstance(v,str) and v.endswith('/request.json') and Path(v).is_relative_to(writable_root)]
    kwargs['readonly_inputs']=[*kwargs.get('readonly_inputs',[]),*requests]
    r=a.target_php(command,writable_root,*args,**kwargs)
    invocation=Path(r.args[r.args.index('-f')+1]).parent
    dest=OUT/'target-invocations'/invocation.name;shutil.copytree(invocation,dest)
    pre=json.loads((dest/'before-inspect.json').read_bytes())[0];cleanup=json.loads((dest/'cleanup.json').read_bytes())
    assert pre['HostConfig']['ReadonlyRootfs'] and pre['HostConfig']['NetworkMode']=='none' and not pre['HostConfig']['PortBindings']
    assert not next(m['RW'] for m in pre['Mounts'] if m['Destination']=='/app')
    assert cleanup['absent'] and cleanup['compose_down_exit']==0
    invocations.append({'path':str(dest.relative_to(ROOT)),'php_argv':command,'exit':r.returncode,'cleanup':cleanup});write('results.json',{'cases':rows,'invocations':invocations})
    return r
c.target_php=target
version=SCRATCH/'version';version.mkdir()
r=target(['-r',"echo json_encode(['php'=>PHP_VERSION,'sapi'=>PHP_SAPI,'product_loaded'=>class_exists('App\\\\Runtime\\\\RuntimeApplication',false)],JSON_THROW_ON_ERROR);"],version)
assert r.returncode==0 and json.loads(r.stdout)=={'php':'8.5.8','sapi':'cli','product_loaded':False}
write('target-version.json',json.loads(r.stdout))
fixture=SCRATCH/'independent-literals';fixture.mkdir()
(fixture/'entry.php').write_text(r'''<?php namespace Peer;
class Subject { public static function Allowed() {} private static function Hidden() {} public function InstanceOnly() {} }
function ordinary($object) { foreach (['blade', 'php'] as $item) {} $aliases = ['Alias' => Subject::class, 'Other' => Subject::class]; return ['concrete','shared'] === ['target_source','registration_source'] && 'Peer\\Subject::Hidden' === 'Peer\\Subject::Hidden' && $object::class; }
function namedGood() { return array_filter(callback: [Subject::class, 'aLLoWeD'], array: []); }
function namedPrivate() { return array_filter(array: [], callback: [Subject::class, 'Hidden']); }
function namedUnknown() { return call_user_func_array(args: [], callback: ['Missing', 'Nope']); }
function instanceEscape() { return [Subject::class, 'InstanceOnly']; }
function publicString() { return 'Peer\\Subject::ALLOWED'; }
function publicFirst() { return Subject::ALLOWED(...); }
function variableCall($class, $method) { return $class::$method(); }
function unknownArray($object,$method) { return call_user_func([$object,$method]); }
function keyedPrivate() { return ([0 => Subject::class, 1 => 'Hidden'])(); }
function wrappedPrivate() { return ([Subject::class, 'Hidden'] ?? [Subject::class, 'Allowed'])(); }
function instanceCase($app) { $app->MaKe('thing'); $app->SiNgLeToN('thing', Subject::class); }
''')
fresh, symbols, native=c._analysis(fixture,php='target',scratch=SCRATCH,_include_native=True)
write('independent-literals-analysis.json',fresh)
group={}
for row in fresh['di']['members'].values(): group.setdefault(row['enclosing_symbol'],[]).append(row)
write('independent-members-by-symbol.json',group)
assert not group.get('Peer\\ordinary')
for name,expected in [('namedGood','pass'),('namedPrivate','denied'),('instanceEscape','denied'),('publicString','pass'),('publicFirst','pass')]:
    matches=[row for row in group.get('Peer\\'+name,[]) if row['dispatch']=='static_callable']
    assert len(matches)==1
    observe('public_static_declaration_'+name,lambda row=matches[0]:di._verify_static_callable(fixture,fresh,row),expected)
for name in ['namedUnknown','variableCall','unknownArray']:
    assert any(row['dispatch'] in {'dynamic_static','static_callable'} for row in group['Peer\\'+name])
assert {row['member'] for row in group['Peer\\instanceCase']}=={'MaKe','SiNgLeToN'}
for name,source in [
    ('ordinary_data',"<?php function data($x) { foreach (['blade','php'] as $item) {} $aliases=['Alias'=>\\Peer\\Subject::class]; return ['concrete','shared'] === ['target_source','registration_source'] && 'Peer\\\\Subject::Hidden' === 'Peer\\\\Subject::Hidden' && $x::class; }"),
    ('keyed_private',"<?php namespace Peer; class Subject { private static function Hidden() {} } function keyed() { return ([0 => Subject::class, 1 => 'Hidden'])(); }"),
    ('wrapped_private',"<?php namespace Peer; class Subject { private static function Hidden() {} public static function Allowed() {} } function wrapped() { return ([Subject::class,'Hidden'] ?? [Subject::class,'Allowed'])(); }")]:
    subject=SCRATCH/name;subject.mkdir();(subject/'entry.php').write_text(source)
    analysis,_,ns=c._analysis(subject,php='target',scratch=SCRATCH,_include_native=True);write(name+'-analysis.json',analysis)
    observe('mandatory_DI_'+name,lambda:di.verify_di_admission(subject,analysis,None,{'schema_version':1,'recipes':[]},_context=c._mint_context(subject,analysis,ns,None,None,None)),'pass' if name=='ordinary_data' else 'denied')
stage=SCRATCH/'technical-stage';stage.mkdir()
recipes=json.loads((ROOT/di.RECIPE_PATH).read_bytes())
base=set(di._GUARD_SOURCE_HASHES)|set(di.FIELD_METADATA.values())|{row['source']['path'] for row in recipes['recipes']}
def copy_paths(paths):
    for p in paths:
        dest=stage/p;dest.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/p,dest)
copy_paths(base|{di.RECIPE_PATH})
analysis,_,ns=c._analysis(stage,php='target',scratch=SCRATCH,_include_native=True);write('technical-stage-analysis.json',analysis)
observe('eighteen_recipes_and_two_replacements',lambda:{'recipes':len(di.validate_recipes(recipes,analysis)['recipes']),'replacements':sum(row['replaces'] is not None for row in recipes['recipes'])})
bridges=[]
for bridge in analysis['di']['guard_bridges'].values():
    callee=bridge['callee'];body=(stage/callee['path']).read_bytes()[slice(*callee['byte_span'])]
    if callee['symbol'].lower().endswith('::call'): observe('actual_controlled_Container_call',lambda b=bridge:di._verify_guards(stage,analysis['di'],b))
    else: assert body==b'$this->build($concrete)'
    bridges.append({'descriptor':bridge,'callee_bytes':body.decode()})
assert len(bridges)==2;write('controlled-bridges.json',bridges)
audit=stage/di.AUDIT_PATH;audit.parent.mkdir(exist_ok=True);audit.write_bytes(di.audit_bytes(analysis['di']))
selected,_=c._canonical_selection(analysis,'community','console',root=stage)
observe('technical_stage_diagnostic',lambda:di.verify_di_admission(stage,analysis,selected,recipes,_context=c._mint_context(stage,analysis,ns,selected,'community','console')),'denied','Unresolved dynamic static DI dispatch unavailable')
remaining=[dict(row,source_bytes=(stage/row['path']).read_bytes()[slice(*row['call_span'])].decode()) for row in analysis['di']['members'].values() if row['dispatch'] in {'dynamic_static','static_callable'}]
assert len(remaining)==11;write('remaining-eleven.json',remaining)
realdata=[]
for p in base:
    body=(stage/p).read_bytes()
    for literal in [b"['blade', 'php']",b"['concrete', 'shared']",b"['target_source', 'registration_source']",b"'Illuminate\\\\Routing\\\\RoutingServiceProvider::registerUrlGenerator'"]:
        pos=0
        while (pos:=body.find(literal,pos))>=0:
            span=[pos,pos+len(literal)];assert not any(row['path']==p and row['call_span']==span for row in analysis['di']['members'].values())
            realdata.append({'path':p,'sha256':a.digest(body),'span':span,'bytes':literal.decode(),'callable_rows':[]});pos+=len(literal)
assert len(realdata)>=5;write('actual-data-spans.json',realdata)
copy_paths({record['source']['path'] for record in selected['records'].values()}|{cb['path'] for record in selected['records'].values() for cb in record.get('callbacks',{}).values() if cb})
for spelling in ['call','CALL','CaLl']:
    entry=stage/'peer-raw.php';entry.write_text("<?php function peerRaw($app) { return \\iLLuminate\\Container\\bOUNDmETHOD::"+spelling+"($app,'strlen'); }")
    fresh,symbols,ns=c._analysis(stage,php='target',scratch=SCRATCH,_include_native=True);write('raw-'+spelling+'-analysis.json',fresh)
    audit.write_bytes(di.audit_bytes(fresh['di']))
    selected,_=c._canonical_selection(fresh,'community','console',root=stage)
    coverage=copy.deepcopy(fresh);coverage['classifications']={key:{} for key in coverage['sites']}
    process=selected['process'];records=selected['records'];supplied={'process':process,'records':records}
    classmap={row['target']:row['source']['path'] for row in records.values() if row['kind']=='provider'}
    contexts=[];held=[];original=di.verify_di_admission
    def inspect(*args,**kwargs):
        ctx=kwargs['_context'];held.append(ctx);contexts.append({'id':id(ctx),'analysis_sha256':ctx.analysis_sha256,'scanner_sha256':ctx.scanner_sha256,'role':ctx.role})
        return original(*args,**kwargs)
    with patch.object(di,'verify_di_admission',side_effect=inspect):
        for mode in ['direct','staged','reused']:
            def consume():
                if mode=='staged':
                    compiled=composition.compile_structure_inputs(strict=False,di_subject=(stage,fresh,'community'))[0]['composition']
                    staged={'profiles':{'community':{'modules':compiled['profiles']['community']['modules'],'processes':{'console':process}}},'records':records}
                    return c.verify_staged_gate(stage,coverage,{},staged,'community',{'classmap':classmap},{},php='target',scratch=SCRATCH)
                kwargs={} if mode=='direct' else {'_verified_scan':fresh,'_verified_symbols':symbols,'_verified_native':ns,'_verified_di':fresh['di'],'_di_context':c._mint_context(stage,fresh,ns,selected,'community','console'),'_scan_authority':c._SCANNED_SUBJECT}
                return c.verify_coverage(stage,coverage,{},classmap,ns,php='target',runtime='community',role='console',process_composition=supplied,scratch=SCRATCH,proof_executor=lambda *args: (_ for _ in ()).throw(AssertionError('Proof executor must not run')),**kwargs)
            observe('mandatory_'+mode+'_raw_'+spelling,consume,'denied','Raw BoundMethod::call unavailable')
    assert len(contexts)==3 and len({id(ctx) for ctx in held})==3;write('raw-'+spelling+'-private-contexts.json',contexts);entry.unlink()
after={p:a.digest((ROOT/p).read_bytes()) for p in before};write('inputs-after.json',after);assert before==after
ids=[r['cleanup']['container_id'] for r in invocations]
absences=[]
for cid in ids:
    r=subprocess.run(['docker','inspect',cid],capture_output=True,text=True)
    absences.append({'id':cid,'command':['docker','inspect',cid],'exit':r.returncode,'stdout':r.stdout,'stderr':r.stderr});assert r.returncode!=0
write('exact-cleanup-absence.json',absences)
write('results.json',{'cases':rows,'invocations':invocations,'immutable_inputs':before==after,'owned_ids':ids,'unexpected':[row for row in rows if not row['met']]})
print(json.dumps({'cases':len(rows),'unexpected':[row['case'] for row in rows if not row['met']],'target_invocations':len(invocations),'immutable':before==after}))

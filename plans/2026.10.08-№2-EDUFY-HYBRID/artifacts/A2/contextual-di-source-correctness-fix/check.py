#!/usr/bin/env python3
"""Focused source correctness receipts. Pure AST; no product execution."""
import copy, importlib.util, json, shutil, sys, subprocess
from pathlib import Path
from unittest.mock import patch
sys.dont_write_bytecode = True
ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
SCRATCH = ROOT / 'storage/hybrid/contextual-di-source-correctness-fix-20261009'
sys.path.insert(0, str(ROOT / 'scripts/hybrid'))
import artifacts as a
import composition
spec = importlib.util.spec_from_file_location('fix_checks_coverage', ROOT / 'scripts/hybrid/source-coverage.py')
c = importlib.util.module_from_spec(spec);sys.modules[spec.name] = c;spec.loader.exec_module(c)
di = c.source_di
cases=[];invocations=[]
frozen_sources={path:a.digest((ROOT/path).read_bytes()) for path in ['scripts/hybrid/source-di.php','scripts/hybrid/source-di.py','scripts/hybrid/test-source-di.py','scripts/hybrid/source-scan.php']}
def write(name,value): (OUT/name).write_text(json.dumps(value,indent=2,ensure_ascii=False)+'\n')
def check(label,fn,expected='pass',contains=None):
    try: result=fn()
    except Exception as error:
        outcome='denied' if isinstance(error,ValueError) else 'unhandled'
        result={'type':type(error).__name__,'message':str(error)}
    else: outcome='pass'
    row={'case':label,'outcome':outcome,'result':result,'expected':expected,'expectation_met':outcome==expected and (contains is None or contains in str(result))}
    cases.append(row);write('focused-results.json',{'cases':cases,'invocations':invocations})
    return result

def target(command,writable_root,*args,**kwargs):
    # The authenticated helper inspects rendered config, pinned image and exact
    # actual container before start. Its /app mount and fixture source are readonly.
    request_inputs=[Path(arg) for arg in command if isinstance(arg,str) and arg.endswith('/request.json') and Path(arg).is_relative_to(writable_root)]
    kwargs['readonly_inputs']=[*kwargs.get('readonly_inputs',[]),*request_inputs]
    result=a.target_php(command,writable_root,*args,**kwargs)
    invocation=Path(result.args[result.args.index('-f')+1]).parent
    dest=OUT/'target-invocations'/invocation.name;dest.mkdir(parents=True,exist_ok=True)
    for path in invocation.iterdir():
        if path.is_file():shutil.copyfile(path,dest/path.name)
    before=json.loads((dest/'before-inspect.json').read_bytes())[0]
    cleanup=json.loads((dest/'cleanup.json').read_bytes())
    assert before['HostConfig']['NetworkMode']=='none' and before['HostConfig']['ReadonlyRootfs'] and not before['HostConfig']['PortBindings']
    assert all(not mount['RW'] for mount in before['Mounts'] if mount['Destination']=='/app')
    assert cleanup['absent'] and cleanup['compose_down_exit']==0
    invocations.append({'path':str(dest.relative_to(ROOT)),'command':command,'exit':result.returncode,'cleanup':cleanup})
    write('focused-results.json',{'cases':cases,'invocations':invocations})
    return result
c.target_php=target
before={p:a.digest((ROOT/p).read_bytes()) for p in set(di._GUARD_SOURCE_HASHES)|{di.RECIPE_PATH,'scripts/hybrid/source-symbols.php','scripts/hybrid/artifacts.py','scripts/hybrid/source-di.schema.json','scripts/hybrid/runtime-di-bindings.schema.json'}}
assert before['scripts/hybrid/artifacts.py']=='50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431'
write('immutable-before.json',before)
write('precreate-isolation.json',{'pinned_image':c.IMAGE_DIGEST,'root_readonly':str(ROOT),'network':'none','ports':[],'no_DB':True,'no_product_autoload':True,'only_owned_writable_outputs':'storage/hybrid/contextual-di-source-correctness-fix-20261009/** scan/internals/version output and exact invocation cache/tmpfs','prestart_actual_inspection':'authenticated artifacts.target_php _target_container before docker start','helper_sha256':before['scripts/hybrid/artifacts.py']})
version=SCRATCH/'version';version.mkdir(exist_ok=True)
run=target(['-r',"echo json_encode(['php'=>PHP_VERSION,'sapi'=>PHP_SAPI,'product_loaded'=>class_exists('App\\\\Runtime\\\\RuntimeApplication',false)],JSON_THROW_ON_ERROR).PHP_EOL;"],version)
assert run.returncode==0;version_result=json.loads(run.stdout);assert version_result=={'php':'8.5.8','sapi':'cli','product_loaded':False};write('target-version.json',version_result)
stage=SCRATCH/'stage'
shutil.rmtree(stage)
stage.mkdir()
recipes=json.loads((ROOT/di.RECIPE_PATH).read_bytes())
base_paths=set(di._GUARD_SOURCE_HASHES)|set(di.FIELD_METADATA.values())|{row['source']['path'] for row in recipes['recipes']}
for path in base_paths|{di.RECIPE_PATH}:
    destination=stage/path;destination.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/path,destination)
assert {p:a.digest((stage/p).read_bytes()) for p in base_paths}=={p:a.digest((ROOT/p).read_bytes()) for p in base_paths}
fresh,symbols,native=c._analysis(stage,php='target',scratch=SCRATCH,_include_native=True)
write('current-technical-stage-analysis.json',fresh)
check('current_eighteen_recipe_AST_joins',lambda: {'count':len(di.validate_recipes(recipes,fresh)['recipes']),'replacements':sum(row['replaces'] is not None for row in recipes['recipes'])})
for bridge in fresh['di']['guard_bridges'].values():
    if bridge['callee']['symbol'].endswith('::call'):
        check('controlled_bridge_call',lambda bridge=bridge:di._verify_guards(stage,fresh['di'],bridge))
    else:
        assert (stage/bridge['callee']['path']).read_bytes()[slice(*bridge['callee']['byte_span'])]==b'$this->build($concrete)'
        check('controlled_bridge_resolve_exact_callee_and_current_pins',lambda: {'callee':'$this->build($concrete)','current_guard_pins':all(fresh['di']['files'][p]==h for p,h in di._GUARD_SOURCE_HASHES.items())})
# Actual literal source data, not a path/name allowlist in the scanner.
data_rows=[]
for path in base_paths:
    body=(stage/path).read_bytes()
    for literal in (b"['blade', 'php']",b"['concrete', 'shared']",b"['target_source', 'registration_source']",b"'Illuminate\\\\Routing\\\\RoutingServiceProvider::registerUrlGenerator'",b"'Illuminate\\\\Container\\\\Container::singleton'",b"'Illuminate\\\\Container\\\\Container::scoped'"):
        start=0
        while (start:=body.find(literal,start))>=0:
            span=[start,start+len(literal)];rows=[row for row in fresh['di']['members'].values() if row['path']==path and row['call_span']==span]
            assert not rows;data_rows.append({'path':path,'source_sha256':a.digest(body),'span':span,'bytes':literal.decode(),'callable_rows':rows});start+=len(literal)
assert len(data_rows)>=7;write('authentic-corrected-data-rows.json',data_rows)
selected,_=c._canonical_selection(fresh,'community','console',root=stage)
audit=stage/di.AUDIT_PATH;audit.parent.mkdir(exist_ok=True);audit.write_bytes(di.audit_bytes(fresh['di']))
check('authentic_technical_stage_genuine_remaining_dispatch',lambda:di.verify_di_admission(stage,fresh,selected,recipes,_context=c._mint_context(stage,fresh,native,selected,'community','console')),'denied','Unresolved dynamic static DI dispatch unavailable')
remaining=[dict(row,source_bytes=(stage/row['path']).read_bytes()[slice(*row['call_span'])].decode()) for row in fresh['di']['members'].values() if row['dispatch'] in {'dynamic_static','static_callable'}]
write('remaining-genuine-dispatch-dependencies.json',remaining)
assert all(row['member'] in {'boot','newInstance'} for row in fresh['di']['members'].values() if row['dispatch']=='static_callable')
# Stage the exact selected source/callback inventory before the three-path check.
selected_paths={record['source']['path'] for record in selected['records'].values()}
selected_paths|={callback['path'] for record in selected['records'].values() for callback in record.get('callbacks',{}).values() if callback is not None}
for path in selected_paths:
    destination=stage/path;destination.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/path,destination)
# Actual three mandatory consumer entrypoints on independent scans and contexts.
for spelling in ('call','CALL','CaLl'):
    entry=stage/'raw-case-negative.php'
    entry.write_text("<?php function rawCaseNegative($app) { return \\iLLuminate\\Container\\bOUNDmETHOD::"+spelling+"($app, 'strlen'); }")
    analysis,symbols,native=c._analysis(stage,php='target',scratch=SCRATCH,_include_native=True)
    write('raw-'+spelling+'-analysis.json',analysis)
    audit.write_bytes(di.audit_bytes(analysis['di']))
    selected,_=c._canonical_selection(analysis,'community','console',root=stage)
    coverage=copy.deepcopy(analysis);coverage['classifications']={key:{} for key in coverage['sites']}
    process=selected['process'];records=selected['records'];supplied={'process':process,'records':records}
    classmap={row['target']:row['source']['path'] for row in records.values() if row['kind']=='provider'}
    contexts=[];context_objects=[];original=di.verify_di_admission
    def observe(*args,**kwargs):
        context=kwargs['_context'];context_objects.append(context);contexts.append({'identity':id(context),'role':context.role,'scanner_sha256':context.scanner_sha256,'analysis_sha256':context.analysis_sha256})
        return original(*args,**kwargs)
    with patch.object(di,'verify_di_admission',side_effect=observe):
        for mode in ('direct','staged','reused'):
            def consume(mode=mode):
                if mode=='staged':
                    compiled=composition.compile_structure_inputs(strict=False,di_subject=(stage,analysis,'community'))[0]['composition']
                    staged={'profiles':{'community':{'modules':compiled['profiles']['community']['modules'],'processes':{'console':process}}},'records':records}
                    return c.verify_staged_gate(stage,coverage,{},staged,'community',{'classmap':classmap},{},php='target',scratch=SCRATCH)
                kwargs={} if mode=='direct' else {'_verified_scan':analysis,'_verified_symbols':symbols,'_verified_native':native,'_verified_di':analysis['di'],'_di_context':c._mint_context(stage,analysis,native,selected,'community','console'),'_scan_authority':c._SCANNED_SUBJECT}
                return c.verify_coverage(stage,coverage,{},classmap,native,php='target',runtime='community',role='console',process_composition=supplied,scratch=SCRATCH,proof_executor=lambda *args: (_ for _ in ()).throw(AssertionError('Proof must not execute')),**kwargs)
            check('mandatory_'+mode+'_raw_'+spelling,consume,'denied','Raw BoundMethod::call unavailable')
    assert len(contexts)==3 and len({id(context) for context in context_objects})==3;write('raw-'+spelling+'-contexts.json',contexts)
    entry.unlink()
# Fresh positive ordinary-data consumer, and pure AST callable declaration checks.
fixture=SCRATCH/'data-positive';fixture.mkdir(exist_ok=True)
(fixture/'entry.php').write_text("<?php function ordinaryData($object) { foreach (['blade', 'php'] as $x) {} relay('Example::privateMethod'); return ['concrete','shared'] !== ['target_source','registration_source'] && 'Example::privateMethod' === 'Example::privateMethod' && $object::class; }")
analysis,symbols,native=c._analysis(fixture,php='target',scratch=SCRATCH,_include_native=True)
# Omit unproven generic function loading: the private mandatory DI API itself is the bounded data positive.
check('fresh_ordinary_data_mandatory_DI_positive',lambda:di.verify_di_admission(fixture,analysis,None,{'schema_version':1,'recipes':[]},_context=c._mint_context(fixture,analysis,native,None,None,None)))
(fixture/'entry.php').write_text("<?php function reflector($app) { return \\Illuminate\\Container\\BoundMethod::getCallReflector('strlen'); }")
analysis,_,native=c._analysis(fixture,php='target',scratch=SCRATCH,_include_native=True)
check('reflector_ordinary_DI_positive',lambda:di.verify_di_admission(fixture,analysis,None,{'schema_version':1,'recipes':[]},_context=c._mint_context(fixture,analysis,native,None,None,None)))
(fixture/'entry.php').write_text('''<?php namespace RepairCallable;
class Example { public static function Okay() {} private static function Hidden() {} public function instanceOnly() {} }
function supported() { return [Example::class, 'oKaY']; }
function first() { return Example::OKAY(...); }
function quoted() { return 'RepairCallable\\\\example::okay'; }
function privateCallable() { return [Example::class, 'Hidden']; }
function instanceCallable() { return [Example::class, 'instanceOnly']; }
function unknown($class, $method) { return [$class, $method]; }
function dynamic($class, $method, $object) { $class::$method(); $object->$method(); forward_static_call($class); }
function sinks() { return call_user_func([Example::class, 'Okay']); }
function namedSupported() { return array_filter(callback: [Example::class, 'Okay'], array: []); }
function namedUnknown() { return array_filter(callback: ['Missing', 'method'], array: []); }
''')
analysis,_,native=c._analysis(fixture,php='target',scratch=SCRATCH,_include_native=True);write('callable-fixture-analysis.json',analysis)
for row in analysis['di']['members'].values():
    if row['dispatch']=='static_callable':
        name=row['enclosing_symbol'];positive=name in {'RepairCallable\\supported','RepairCallable\\first','RepairCallable\\quoted','RepairCallable\\sinks','RepairCallable\\namedSupported'}
        check('actual_static_callable_'+name,lambda row=row:di._verify_static_callable(fixture,analysis,row),'pass' if positive else 'denied')
assert any(row['dispatch']=='dynamic_static' for row in analysis['di']['members'].values())
assert any(row['dispatch']=='instance_di' and row['member'] is None for row in analysis['di']['members'].values())
check('unknown_dynamic_mandatory_DI_denied',lambda:di.verify_di_admission(fixture,analysis,None,{'schema_version':1,'recipes':[]},_context=c._mint_context(fixture,analysis,native,None,None,None)),'denied','runtime/role/canonical')
after={p:a.digest((ROOT/p).read_bytes()) for p in before};write('immutable-after.json',after);assert before==after
assert frozen_sources=={path:a.digest((ROOT/path).read_bytes()) for path in frozen_sources}
write('frozen-final-source-hashes.json',frozen_sources)
assert all(row['expectation_met'] for row in cases)
write('focused-results.json',{'cases':cases,'invocations':invocations,'immutable':before==after,'target_php':version_result,'outcome':'CDS-R1/R2 focused author checks PASS; authentic technical stage remains denied on independently recorded genuine unresolved dispatch; source acceptance pending'})
print(json.dumps({'cases':len(cases),'unexpected':[x for x in cases if not x['expectation_met']],'target_invocations':len(invocations),'immutable':before==after}))

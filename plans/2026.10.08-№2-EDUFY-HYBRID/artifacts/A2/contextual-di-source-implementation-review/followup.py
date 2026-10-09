#!/usr/bin/env python3
"""Read-only completion of focused review; no repeated target invocation."""
import copy
import importlib.util
import json
from pathlib import Path
import sys
sys.dont_write_bytecode=True
ROOT=Path(__file__).resolve().parents[5]
OUT=Path(__file__).resolve().parent
SCRATCH=ROOT/'storage/hybrid/contextual-di-source-implementation-review'
sys.path.insert(0,str(ROOT/'scripts/hybrid'))
import artifacts as a
import composition
spec=importlib.util.spec_from_file_location('review_completion_coverage',ROOT/'scripts/hybrid/source-coverage.py')
c=importlib.util.module_from_spec(spec);sys.modules[spec.name]=c;spec.loader.exec_module(c)
di=c.source_di
cases=[]
def check(label,fn,expected='pass',contains=None):
    try: result=fn()
    except Exception as error:
        outcome='denied' if isinstance(error,ValueError) else 'unhandled'
        result={'type':type(error).__name__,'message':str(error)}
    else:outcome='pass'
    cases.append({'case':label,'outcome':outcome,'result':result,'expected':expected,'expectation_met':outcome==expected and (contains is None or contains in str(result))})

# Correct the reviewer's first positive fixture classification without repeating
# the target scan or discarding the original failed fixture result.
root=SCRATCH/'ordinary'
fresh,symbols,native=c._analysis(root,php='php',scratch=SCRATCH,_include_native=True)
coverage=copy.deepcopy(fresh)
coverage['classifications']={key:{'load_stage':'declaration','resolution':'nonloading','nonloading_reason':c.NONLOADING[site['token_kind']]} for key,site in fresh['sites'].items()}
check('corrected_ordinary_source_consumer_positive',lambda:c.verify_coverage(root,coverage,{}, {},native,php='php'))

# PHP method names are case-insensitive; verify the real private-context
# admission API rather than a reimplementation of the guard comparison.
for spelling in ('call','CALL','CaLl','getCallReflector'):
    root=SCRATCH/('method-'+spelling);root.mkdir(exist_ok=True)
    (root/'entry.php').write_text("<?php function reviewEntry($app) { return \\Illuminate\\Container\\BoundMethod::"+spelling+"($app, 'strlen'); }")
    fresh,symbols,native=c._analysis(root,php='php',scratch=SCRATCH,_include_native=True)
    context=c._mint_context(root,fresh,native,None,None,None)
    result=check('raw_method_'+spelling,lambda:di.verify_di_admission(root,fresh,None,{'schema_version':1,'recipes':[]},_context=context),'denied' if spelling=='call' else 'pass')

# One positive prospective declaration fixture, then isolated semantic and
# ordinary invalid-input cases through the real compiler validator.
root=SCRATCH/'context';path='Modules/Social/Review.php'
target=root/path;target.parent.mkdir(parents=True,exist_ok=True)
target.write_text('''<?php namespace Social\\Review;
class Target { public function __construct(public string $name) {} }
class Factory { public static function create(\\App\\Runtime\\RuntimeApplication $app) { return 'value'; } }
class Provider { public function register($app) { $app->registerContextual('review.context'); } }
''')
metadata=composition.ast_metadata(root,path)
def descriptor(symbol):
    method=metadata['di_methods'][symbol]
    return {'path':path,'sha256':a.digest(target.read_bytes()),'symbol':symbol,'start_line':method['start_line'],'end_line':method['end_line']}
record={'id':'review.context','kind':'di_context','a1_ids':[],'processes':['console'],'provider':'review.provider','target':'Social\\Review\\Target','source':{'path':path,'sha256':a.digest(target.read_bytes())},'disposition':'active','capability':'review.factory','depends_on':[], 'parameter':'name','selector':'parameter_name','lifetime':'invocation','factory':{'class':'Social\\Review\\Factory','method':'create','source':descriptor('Social\\Review\\Factory::create')},'target_source':descriptor('Social\\Review\\Target::__construct'),'registration_source':descriptor('Social\\Review\\Provider::register')}
analysis,symbols,native=c._analysis(root,php='php',scratch=SCRATCH,_include_native=True)
selected={'runtime':'community','role':'console','process':{'providers':['Social\\Review\\Provider']},'records':{'review.provider':{'kind':'provider','target':'Social\\Review\\Provider','source':record['source']}}}
check('prospective_context_actual_validator_positive',lambda:di.validate_context_record(root,record,selected,analysis))
for label,mutate in [('wrong_parameter',lambda r:r.update(parameter='absent')),('wrong_selector',lambda r:r.update(selector='type')),('wrong_lifetime',lambda r:r.update(lifetime='shared')),('wrong_factory_method',lambda r:r['factory'].update(method='absent')),('extra_factory_field',lambda r:r['factory'].update(approved=True)),('missing_capability',lambda r:r.update(capability=None)),('wrong_provider',lambda r:r.update(provider='absent')),('descriptor_line',lambda r:r['target_source'].update(start_line=999))]:
    bad=copy.deepcopy(record);mutate(bad)
    check('context_'+label,lambda bad=bad:di.validate_context_record(root,bad,selected,analysis),'denied')
profile={'modules':['Social','Messenger'],'process_roles':['console']}
fragment={'schema_version':1,'runtime':'community','modules':['Social','Messenger'],'records':[record]}
capabilities={'review.factory':{'available':True,'owner':'community','reason':'synthetic reviewer fixture'}}
resolver=lambda name:path if name.startswith('Social\\Review\\') else None
check('context_fragment_positive',lambda:composition.validate_fragment(root,fragment,profile,{}, {'community':['Social','Messenger']},capabilities,{},resolver))
for label,mutate in [('null_factory_method',lambda r:r['factory'].update(method=None)),('list_target_symbol',lambda r:r['target_source'].update(symbol=[])),('bad_factory_class',lambda r:r['factory'].update(**{'class':42}))]:
    bad=copy.deepcopy(record);mutate(bad)
    bad_fragment=copy.deepcopy(fragment);bad_fragment['records']=[bad]
    check('invalid_input_'+label,lambda bad_fragment=bad_fragment:composition.validate_fragment(root,bad_fragment,profile,{}, {'community':['Social','Messenger']},capabilities,{},resolver),'unhandled')

baseline=json.loads((OUT/'actual-target-analysis.json').read_bytes())
offender=None
for row in baseline['di']['members'].values():
    if row['dispatch']!='static_callable':continue
    try:di._verify_static_callable(SCRATCH/'stage',baseline,row)
    except ValueError as error:
        offender={'row':row,'bytes':(SCRATCH/'stage'/row['path']).read_bytes()[slice(*row['call_span'])].decode(),'error':str(error)};break
(OUT/'first-actual-stage-offender.json').write_text(json.dumps(offender,indent=2)+'\n')
before=json.loads((OUT/'immutable-before.json').read_bytes())
after={path:a.digest((ROOT/path).read_bytes()) for path in before}
assert before==after
(OUT/'followup-results.json').write_text(json.dumps({'cases':cases,'immutable':before==after,'target_invocations':0,'original_fixture_failure_retained':'ordinary_source_consumer_positive used wrong classification fields; corrected here'},indent=2)+'\n')
print(json.dumps({'cases':len(cases),'unexpected':[r for r in cases if not r['expectation_met']],'immutable':before==after,'first_actual_stage_offender':offender}))

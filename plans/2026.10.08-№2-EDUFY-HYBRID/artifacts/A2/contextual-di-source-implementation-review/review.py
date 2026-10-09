#!/usr/bin/env python3
"""Independent finite source review. Production source remains read-only."""
import copy
import hashlib
import importlib.util
import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
SCRATCH = ROOT / 'storage/hybrid/contextual-di-source-implementation-review'
sys.dont_write_bytecode = True
sys.path.insert(0, str(ROOT / 'scripts/hybrid'))
import artifacts as a
import composition

def load(name, path):
    spec = importlib.util.spec_from_file_location(name, path)
    module = importlib.util.module_from_spec(spec)
    sys.modules[name] = module
    spec.loader.exec_module(module)
    return module

c = load('review_source_coverage', ROOT / 'scripts/hybrid/source-coverage.py')
di = c.source_di
def write(name, value):
    (OUT / name).write_text(json.dumps(value, indent=2, ensure_ascii=False) + '\n')

lease = json.loads((ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID/execution/A2-contextual-di-source-lease.json').read_bytes())
protected_paths = sorted(set(lease['paths']) | set(di._GUARD_SOURCE_HASHES) | {'scripts/hybrid/artifacts.py', 'scripts/hybrid/source-symbols.php'})
before = {path: a.digest((ROOT / path).read_bytes()) for path in protected_paths}
assert before['scripts/hybrid/source-di.py'] == 'ce79973ca9788047121e27b210ebeb80a2fd914eb14ec65e2a2b2726edefb1ac'
assert before[di.RECIPE_PATH] == '59068236f9724b805385c43d18de40269652ce4cffdffd0adfb222906906fe13'
assert before['scripts/hybrid/artifacts.py'] == '50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431'
write('immutable-before.json', before)
recipes = json.loads((ROOT / di.RECIPE_PATH).read_bytes())
cases = []
def check(label, fn, expected='pass', contains=None):
    try:
        result = fn()
    except Exception as error:
        result = {'type': type(error).__name__, 'message': str(error)}
        outcome = 'denied' if isinstance(error, ValueError) else 'unhandled'
    else:
        outcome = 'pass'
    case = {'case': label, 'outcome': outcome, 'result': result, 'expected': expected}
    if contains is not None:
        case['expected_message'] = contains
    case['expectation_met'] = outcome == expected and (contains is None or contains in str(result))
    cases.append(case)
    return result

stage = SCRATCH / 'stage'
stage.mkdir(parents=True, exist_ok=True)
paths = sorted(set(di._GUARD_SOURCE_HASHES) | {r['source']['path'] for r in recipes['recipes']} | set(di.FIELD_METADATA.values()))
for path in paths + [di.RECIPE_PATH]:
    target = stage / path
    target.parent.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(ROOT / path, target)
fixture = stage / 'review-fixture.php'
fixture.write_text('''<?php namespace IndependentSourceReview;
use Illuminate\\Container\\BoundMethod as Raw;
use Foreign\\Group\\{Helper as Alias};
class Example {
    public static function okay() {}
    private static function hidden() {}
    public function instanceOnly() {}
    public static function inheritedSpelling() { return self::okay(...); }
}
#[\\SensitiveParameter] function attrs(#[\\SensitiveParameter] string $name) {}
function lowercase($app) { return Raw::call($app, 'strlen'); }
function uppercase($app) { return Raw::CALL($app, 'strlen'); }
function reflector($app) { return Raw::getCallReflector('strlen'); }
function data() { return ['blade', 'php']; }
function callableArray() { return [Example::class, 'okay']; }
function firstClass() { return Example::okay(...); }
function callableString() { return 'IndependentSourceReview\\\\Example::okay'; }
function unresolved($class, $name, $object) { $class::$name(); $class::$field; $object->$name(); return [$class, $name]; }
function dispatcher($callback) { return forward_static_call($callback); }
function register($app, $value) { $app->singleton('review.synthetic', function ($app) use (&$value) { return $value; }); }
throw new \\RuntimeException('Independent fixture must not execute');
''')
paths.append('review-fixture.php')
request = {'root': '/app/' + stage.relative_to(ROOT).as_posix(), 'paths': paths, 'mode': 'analysis'}
request_path = SCRATCH / 'request.json'
request_path.write_bytes(a.canonical(request) + b'\n')
probe = SCRATCH / 'probe.php'
probe.write_text('''<?php
$scanner=$argv[3];$request=$argv[1];$output=$argv[2];
$argv=[$scanner,'--input',$request];ob_start();require $scanner;$bytes=ob_get_clean();
if(file_put_contents($output,$bytes)!==strlen($bytes)){throw new RuntimeException('Capture failed');}
class IndependentLanguageCase { public static function call() { return 'case-insensitive'; } }
echo json_encode(['php'=>PHP_VERSION,'sapi'=>PHP_SAPI,'analysis_sha256'=>hash('sha256',$bytes),
 'bytes'=>strlen($bytes),'case_control'=>IndependentLanguageCase::CALL(),
 'product_loaded'=>class_exists('App\\\\Runtime\\\\RuntimeApplication',false)],JSON_THROW_ON_ERROR).PHP_EOL;
''')
precreate = {'helper_sha256': before['scripts/hybrid/artifacts.py'],
    'pinned_image': c.IMAGE_DIGEST, 'readonly_root': str(ROOT),
    'readonly_inputs': [str(probe), str(request_path), str(stage)],
    'only_writable_task_output': str(SCRATCH), 'network': 'none', 'ports': [],
    'no_db': True, 'no_product_autoload': True,
    'helper_precreate_render_and_actual_prestart_checks': 'artifacts.py:419-440',
    'exact_owned_cleanup': 'artifacts.py:450-467'}
write('precreate-isolation.json', precreate)
command = [str(probe), str(request_path), str(SCRATCH / 'target-analysis.json'), str(c.SCANNER)]
run = a.target_php(command, SCRATCH, readonly_inputs=[probe, request_path, stage])
invocation = Path(run.args[run.args.index('-f') + 1]).parent
receipt = OUT / 'target-invocation' / invocation.name
receipt.mkdir(parents=True, exist_ok=True)
for name in ('compose.json', 'rendered-config.json', 'commands.json', 'image-inspect.json', 'before-inspect.json', 'after-inspect.json', 'execution.json', 'cleanup.json', 'cleanup.log', 'absence.log'):
    shutil.copyfile(invocation / name, receipt / name)
(OUT / 'target.stdout').write_text(run.stdout)
(OUT / 'target.stderr').write_text(run.stderr)
assert run.returncode == 0, run.stderr
target = json.loads(run.stdout)
assert target['php'] == '8.5.8' and target['sapi'] == 'cli' and target['product_loaded'] is False
data = (SCRATCH / 'target-analysis.json').read_bytes()
assert a.digest(data) == target['analysis_sha256'] and len(data) == target['bytes']
(OUT / 'actual-target-analysis.json').write_bytes(data)
analysis = json.loads(data)
check('target_exact_six_field_audit', lambda: {'keys': sorted(di.validate_audit(analysis))})
check('actual_eighteen_recipes_ast_relays', lambda: {'recipes': len(di.validate_recipes(recipes, analysis)['recipes']), 'replacements': sum(r['replaces'] is not None for r in recipes['recipes'])})
bridges = list(analysis['di']['guard_bridges'].values())
call_bridge = next(b for b in bridges if b['callee']['symbol'] == 'Illuminate\\Container\\Container::call')
build_bridge = next(b for b in bridges if b['callee']['symbol'] == 'Illuminate\\Container\\Container::resolve')
check('guard_actual_source_pins', lambda: di._verify_guards(stage, analysis['di'], call_bridge))
check('resolve_build_exact_span', lambda: (stage / build_bridge['callee']['path']).read_bytes()[slice(*build_bridge['callee']['byte_span'])].decode())
assert cases[-1]['result'] == '$this->build($concrete)'
rows = list(analysis['di']['members'].values())
fixture_rows = [r for r in rows if r['path'] == 'review-fixture.php']
write('fixture-target-members.json', fixture_rows)
assert any(r['dispatch'] == 'dynamic_static' and r['member'] is None for r in fixture_rows)
assert any(r['dispatch'] == 'instance_di' and r['member'] is None for r in fixture_rows)
assert any(r['member'] == 'CALL' and r['static_class'] == 'Illuminate\\Container\\BoundMethod' for r in fixture_rows)
callable_row = next(r for r in fixture_rows if r['static_class'] == 'IndependentSourceReview\\Example' and r['member'] == 'okay')
check('literal_public_static_callable_positive', lambda: di._verify_static_callable(stage, analysis, callable_row))
bad_callable = dict(callable_row, member='hidden')
check('private_static_callable_negative', lambda: di._verify_static_callable(stage, analysis, bad_callable), 'denied')
bad_callable = dict(callable_row, member='instanceOnly')
check('instance_static_callable_negative', lambda: di._verify_static_callable(stage, analysis, bad_callable), 'denied')
data_rows = [r for r in rows if r['dispatch'] == 'static_callable' and (r['static_class'], r['member']) in [('blade','php'), ('concrete','shared'), ('target_source','registration_source')]]
write('ordinary-array-false-positives.json', data_rows)
for index, row in enumerate(data_rows):
    check('ordinary_data_array_' + str(index), lambda row=row: di._verify_static_callable(stage, analysis, row), 'denied', 'Static callable exact shipped class declaration required')
metadata_analysis = {'di': analysis['di']}
for identity in di.FIELD_METADATA:
    row = {'identity': identity, 'scope': 'class'}
    check('finite_metadata_positive_' + identity, lambda row=row: di._verify_attribute(stage, metadata_analysis, row))
    check('finite_metadata_parameter_scope_' + identity, lambda identity=identity: di._verify_attribute(stage, metadata_analysis, {'identity': identity, 'scope': 'parameter'}), 'denied')
check('unknown_metadata_negative', lambda: di._verify_attribute(stage, metadata_analysis, {'identity':'Unknown\\Metadata', 'scope':'class'}), 'denied')
for name in ('members', 'attributes', 'registrations', 'guard_bridges'):
    bad = copy.deepcopy(analysis)
    key = next(iter(bad['di'][name]))
    bad['di'][name][key]['extra'] = True
    check('audit_closed_' + name, lambda bad=bad: di.validate_audit(bad), 'denied')
for label, mutation in [('role_boolean', lambda r:r['recipes'][0].update(approved=True)), ('recipe_omission', lambda r:r['recipes'].pop()), ('closure_capture', lambda r:r['recipes'][1]['closure_witness'].update(captures=[{'name':'fake','by_reference':False}])), ('relay_omission', lambda r:r['recipes'][0].update(relay_sites=[]))]:
    bad = copy.deepcopy(recipes); mutation(bad)
    check(label, lambda bad=bad:di.validate_recipes(bad,analysis), 'denied')

# Actual consumer registration and tuples, with fresh host scans of owned fixtures.
# Host native results are not promoted to target/release authority.
for name, source_text in [('ordinary', '<?php namespace IndependentPlain; class Plain {}'), ('array', "<?php function ordinaryData(){return ['blade','php'];}")]:
    root = SCRATCH / name; root.mkdir(exist_ok=True); (root / 'plain.php').write_text(source_text)
    fresh, symbols, native = c._analysis(root, php='php', scratch=SCRATCH, _include_native=True)
    context = c._mint_context(root, fresh, native, None, None, None)
    check(name + '_fresh_direct_di', lambda root=root,fresh=fresh,context=context:di.verify_di_admission(root,fresh,None,{'schema_version':1,'recipes':[]},_context=context), 'pass' if name == 'ordinary' else 'denied')
    check(name + '_copied_analysis_mint', lambda root=root,fresh=fresh,native=native:c._mint_context(root,copy.deepcopy(fresh),native,None,None,None), 'denied')
    for field in ('members','attributes'):
        bad = copy.deepcopy(fresh)
        bad['di'][field] = {}
        check(name + '_copied_' + field, lambda root=root,bad=bad,context=context:di.verify_di_admission(root,bad,None,{'schema_version':1,'recipes':[]},_context=context), 'denied')
    for kwargs in ({'_verified_scan':fresh}, {'_verified_scan':fresh,'_verified_symbols':symbols,'_verified_native':native}, {'_verified_scan':fresh,'_verified_symbols':symbols,'_verified_native':native,'_verified_di':fresh['di'],'_scan_authority':c._SCANNED_SUBJECT}):
        check(name + '_partial_tuple_' + str(len(kwargs)), lambda root=root,fresh=fresh,native=native,kwargs=kwargs:c.verify_coverage(root,fresh,{}, {},native,php='php',**kwargs), 'denied', 'Untrusted supplied staged')
    if name == 'ordinary':
        coverage=copy.deepcopy(fresh);coverage['classifications']={key:{'load_stage':'declaration','resolution':'non_loading','edge_id':None,'proof_ref':None,'mechanism':'syntactic_namespace'} for key in fresh['sites']}
        check('ordinary_source_consumer_positive', lambda:c.verify_coverage(root,coverage,{}, {},native,php='php'))

# New consumer failure order under authentic selected canonical policies.
fixture.unlink()
fresh, symbols, native = c._analysis(stage, php='php', scratch=SCRATCH, _include_native=True)
selected, actual_recipes = c._canonical_selection(fresh,'community','console',root=stage)
context = c._mint_context(stage,fresh,native,selected,'community','console')
audit_file = stage / di.AUDIT_PATH; audit_file.parent.mkdir(parents=True,exist_ok=True)
check('missing_persisted_stage_audit', lambda:di.verify_di_admission(stage,fresh,selected,actual_recipes,_context=context),'denied','Persisted staged DI audit required')
audit_file.write_bytes(a.canonical(fresh['di']))
check('missing_canonical_newline', lambda:di.verify_di_admission(stage,fresh,selected,actual_recipes,_context=context),'denied','Persisted DI audit bytes differ')
audit_file.write_bytes(di.audit_bytes(fresh['di']))
check('authentic_technical_stage_current_consumer', lambda:di.verify_di_admission(stage,fresh,selected,actual_recipes,_context=context),'denied')
altered=copy.deepcopy(selected);altered['role']='http'
check('other_role_context',lambda:di.verify_di_admission(stage,fresh,altered,actual_recipes,_context=context),'denied','context identity differs')
generated=stage/'vendor/composer/autoload_classmap.php';generated.parent.mkdir(parents=True,exist_ok=True);generated.write_text('<?php return [];')
check('composer_generated_php_missing_from_audit', lambda:di.verify_di_admission(stage,fresh,selected,actual_recipes,_context=context),'denied','fresh complete source inventory differs')
generated.unlink()
documents, stats = composition.compile_structure_inputs(strict=False)
check('explicit_pending_draft_compatibility', lambda: {'status':documents['composition']['status'],'profiles':len(documents['composition']['profiles']),'processes':stats['process_pairs'],'source_closure':stats['source_closure']})
assert documents['composition']['status']=='structure_only_pending_runtime_and_source_closure'

after = {path:a.digest((ROOT/path).read_bytes()) for path in protected_paths}
write('immutable-after.json',after)
assert before==after
cleanup=json.loads((receipt/'cleanup.json').read_bytes())
assert cleanup['absent'] and cleanup['compose_down_exit']==0
inspection=json.loads((receipt/'before-inspect.json').read_bytes())[0]
assert inspection['HostConfig']['NetworkMode']=='none' and inspection['HostConfig']['ReadonlyRootfs'] is True and not inspection['HostConfig']['PortBindings']
assert all(not m['RW'] for m in inspection['Mounts'] if m['Destination'] in ['/app', '/app/'+stage.relative_to(ROOT).as_posix(), '/app/'+probe.relative_to(ROOT).as_posix(), '/app/'+request_path.relative_to(ROOT).as_posix()])
write('focused-results.json',{'cases':cases,'target':target,'target_command':command,'target_exit':run.returncode,'cleanup':cleanup,'immutable':before==after,'host_php':'8.4.1 pure AST/consumer fixtures only','target_invocations':1})
print(json.dumps({'cases':len(cases),'unexpected':[r for r in cases if not r['expectation_met']],'immutable':before==after,'target_php':target['php'],'cleanup':cleanup}))

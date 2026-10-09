#!/usr/bin/env python3
"""Independent readonly detail audit; writes only this review's new artifacts."""
import hashlib
import json
from pathlib import Path
from jsonschema import Draft202012Validator

ROOT = Path('/home/vostrikov/projects/edufy')
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT = PLAN / 'artifacts/A2/source-expression-availability-detail-correction-recheck'
AUTHOR = PLAN / 'artifacts/A2/source-expression-availability-detail-correction'
OLD = PLAN / 'artifacts/A2/source-expression-availability-detail'
REVIEW = PLAN / 'artifacts/A2/source-expression-availability-detail-review'
PEER = PLAN / 'artifacts/A2/contextual-di-executable-expression-recheck'

def read(path):
    return json.loads(path.read_bytes())

def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()

def write(name, value):
    (OUT / name).write_text(json.dumps(value, ensure_ascii=False, indent=2) + '\n')

def check_map(mapping):
    actual = {p: sha(ROOT / p) for p in mapping}
    assert actual == mapping, [p for p in mapping if actual[p] != mapping[p]]
    return actual

anchors = {
    str((PLAN / 'execution/A2-source-expression-availability-detail-correction.md').relative_to(ROOT)): '1bae8940effa733ca90a71d447c00b669fb1836f6eb282b8dbc193c853a943e4',
    str((AUTHOR / 'terminal-result.json').relative_to(ROOT)): 'f21a56cd3ce14e0932874267b7dadce716629d0852f644c7254fc00a5d9806d1',
    str((AUTHOR / 'evidence-index.json').relative_to(ROOT)): '57855dda571ba28bfef58feebecdae6013a59ab3319ff28b6f1a5dbb64251ed4',
}
check_map(anchors)
indexes = {}
for folder, count in ((AUTHOR, 21), (OLD, 28), (REVIEW, 12)):
    mapping = read(folder / 'evidence-index.json')['files']
    assert len(mapping) == count
    check_map(mapping)
    indexes[folder.name] = {'entries': count, 'index_sha256': sha(folder / 'evidence-index.json')}
protected = read(AUTHOR / 'inputs-final.json')
assert len(protected) == 630
assert protected == dict(read(AUTHOR / 'inputs-before.json'), **read(AUTHOR / 'additional-helpers-input-before.json'))
native = {'scripts/hybrid/build-native-authority.py', 'scripts/hybrid/test-native-build-record.py',
          'scripts/hybrid/native-build-record.schema.json', 'docker/php/Dockerfile.cli-authority'}
assert not native.intersection(protected)
write('protected-before.json', check_map(protected))
source14 = read(AUTHOR / 'current-source14.json')
assert len(source14) == 14
check_map(source14)
leases = read(AUTHOR / 'proposed-exact-leases.json')
groups = ['runtime_one_writer', 'source_one_writer', 'compiler_one_writer', 'generated_sequential_root_only']
paths = [p for group in groups for p in leases[group]]
assert len(paths) == len(set(paths)) == 23
for group in groups:
    for path, prior in leases[group].items():
        assert not (ROOT / path).exists() if prior is None else sha(ROOT / path) == prior
assert not set(paths).intersection(native)
check_map(leases['helper_source_unchanged'])
check_map(leases['readonly_public_kernel_pin'])
seed = read(AUTHOR / 'staging-seed.json')
assert len(seed['mandatory_seed_files']) == 192
check_map(seed['mandatory_seed_files'])
assert len(seed['archived_stage13']) == 13
assert len(seed['canonical_draft_selected_records']) == 188
assert seed['selected_record_source_paths'] == 176 and seed['record_invention'] is False
analysis = read(PEER / 'technical-stage-analysis.json')
rows = read(AUTHOR / 'sites26-correction.json')
old = read(OLD / 'sites26.json')
assert len(rows) == len(old) == 26
assert [r['original'] for r in rows] == [r['original'] for r in old]
assert [r['member_id'] for r in rows] == [r['member_id'] for r in old]
assert sum(r['prior_inventory'] == 'preserved11' for r in rows) == 11
assert sum(r['prior_inventory'] == 'new15' for r in rows) == 15
span_count = 0
for row in rows:
    original = row['original']
    member = analysis['di']['members'][row['member_id']]
    assert all(original[k] == v for k, v in member.items())
    assert set(row['ordinary_site_joins']) == set(member['site_ids'])
    for key, site in row['ordinary_site_joins'].items():
        assert site == analysis['sites'][key]
    for desc, span_key in [(original, 'call_span'), (row['parent_source_inspection'], 'byte_span')] + [(d, 'byte_span') for d in row['origin_source_descriptors']]:
        data = (ROOT / desc['path']).read_bytes()
        assert sha(ROOT / desc['path']) == desc['sha256']
        lo, hi = desc[span_key]
        assert data[lo:hi].decode() == desc['source_bytes']
        span_count += 1
essential = ['E01', 'E04', 'E08', 'E11', 'E13']
assert all(r['proposed_treatment'] == 'indispensable_prerequisite_not_implemented' for r in rows if r['label'] in essential)
recipes = read(ROOT / 'architecture/composition/runtime-di-bindings.json')['recipes']
assert len(recipes) == 18
assert {(r['replaces'], r['id']) for r in recipes if r['replaces'] is not None} == {('di.base.recipe.02', 'di.base.recipe.15'), ('di.base.recipe.07', 'di.base.recipe.16')}
for recipe in recipes:
    check_map({recipe['source']['path']: recipe['source']['sha256']})
    matches = [r for r in analysis['di']['registrations'].values() if r['path'] == recipe['source']['path'] and r['call_span'] == recipe['call_span']]
    assert len(matches) == 1
    row = matches[0]
    for field in ['abstract', 'api', 'concrete', 'concrete_kind', 'closure_witness', 'enclosing_symbol', 'relay_sites']:
        assert recipe[field] == row[field], (recipe['id'], field)
    for relay in recipe['relay_sites']:
        check_map({relay['path']: relay['sha256']})
assert recipes[16]['concrete'] == 'App\\Runtime\\LoadRuntimeConfiguration'
relation = read(AUTHOR / 'proposed-relation.schema.json')
origin = read(AUTHOR / 'proposed-origin.schema.json')
for schema in (relation, origin):
    Draft202012Validator.check_schema(schema)
assert relation['$defs']['origin'] == origin['$defs']['origin']
variants = relation['oneOf'][1:]
assert len(variants) == 12
names = [v['properties']['mechanism']['const'] for v in variants]
assert len(set(names)) == 12
for v in variants:
    assert v['additionalProperties'] is False
    assert v['properties']['contract']['additionalProperties'] is False
contracts = {v['properties']['mechanism']['const']: v['properties']['contract'] for v in variants}
assert set(contracts['environment_setup_invocation']['required']) == {'setup', 'detector', 'method', 'scalar_binding_origin'}
assert set(contracts['source_value_binding']['required']) == {'abstract', 'lifetime', 'assignment', 'offset_registration', 'closure_witness', 'detector_origin', 'build_bridge_id'}
assert set(contracts['global_warm_helper']['required']) == {'helper', 'getter', 'global_declaration', 'setter_origin', 'guarded_callers'}
assert contracts['global_warm_helper']['properties']['guarded_callers']['minItems'] == 1
validator = Draft202012Validator(relation)
bridges = read(OLD / 'retained-bridges.json')
assert len(bridges) == 2
for bridge in bridges:
    validator.validate(bridge['descriptor'])
offsets = [r for r in analysis['di']['registrations'].values() if r['enclosing_symbol'] == 'Illuminate\\Container\\Container::offsetSet']
assert len(offsets) == 1 and offsets[0]['concrete_kind'] is None and offsets[0]['closure_witness'] is None

# Independent exact primary-source fragments; lexical evidence, not new AST proofs.
C = 'vendor/laravel/framework/src/Illuminate/Container/Container.php'
A = 'vendor/laravel/framework/src/Illuminate/Foundation/Application.php'
CFG = 'vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/LoadConfiguration.php'
DET = 'vendor/laravel/framework/src/Illuminate/Foundation/EnvironmentDetector.php'
HELP = 'vendor/laravel/framework/src/Illuminate/Foundation/helpers.php'
RA = 'app/Runtime/RuntimeApplication.php'
needles = [
    (C, 'protected static $instance;'), (C, 'protected $methodBindings = [];'),
    (C, 'return isset($this->methodBindings[$method]);'),
    (C, 'call_user_func($this->methodBindings[$method], $instance, $this)'),
    (C, 'public static function setInstance(?ContainerContract $container = null)'),
    (C, 'return static::$instance = $container;'), (C, 'return static::$instance ??= new static;'),
    (C, '$this->bind($offset, $value instanceof Closure ? $value : fn () => $value);'),
    (C, 'call_user_func($this->environmentResolver, $environments)'),
    (A, 'public static function configure(?string $basePath = null)'),
    (A, 'new static::$applicationBuilder(new static($basePath))'),
    (A, 'static::setInstance($this);'), (A, 'public function environment(...$environments)'),
    (A, "return $this['env'] = (new EnvironmentDetector)->detect($callback, $args);"),
    (CFG, 'protected static ?Closure $alwaysUseConfig = null;'),
    (CFG, 'public static function alwaysUse(?Closure $alwaysUseConfig): void'),
    (CFG, " $app->instance('config', $config = new Repository($items));"),
    (CFG, "$app->detectEnvironment(fn () => $config->get('app.env', 'production'));"),
    (CFG, '$app->resolveEnvironmentUsing($app->environment(...));'),
    (DET, 'return $callback();'), (DET, "if (! is_null($value = $this->getEnvironmentArgument($args)))"),
    (HELP, "if (! function_exists('app'))"), (HELP, 'return Container::getInstance();'),
    (HELP, 'return Container::getInstance()->make($abstract, $parameters);'),
    (RA, 'final class RuntimeApplication extends \\Illuminate\\Foundation\\Application'),
    (RA, 'parent::__construct($basePath);'),
    (RA, 'public function offsetSet($offset, $value): void { $this->sourceDI->deny(); }'),
    ('app/Runtime/LoadRuntimeConfiguration.php', 'parent::bootstrap($app);'),
    ('app/Runtime/RegistrationScope.php', "['base_bindings', 'runtime_init', 'register', 'boot', 'callback']"),
    ('bootstrap/app.php', '$app = new RuntimeApplication(dirname(__DIR__), $selection);'),
    ('bootstrap/app.php', '$builder = (new ApplicationBuilder($app))'),
    ('scripts/hybrid/source-coverage.py', 'source_di.verify_di_admission(root, current, selected, recipes, _context=context)'),
    ('scripts/hybrid/source-coverage.py', '_scan_authority=_SCANNED_SUBJECT'),
    ('scripts/hybrid/source-symbols.php', 'No source file or product autoload is executed.'),
]
fragments = []
for path, needle in needles:
    data = (ROOT / path).read_bytes()
    start = data.index(needle.encode())
    fragments.append({'path': path, 'sha256': sha(ROOT / path), 'byte_span': [start, start + len(needle.encode())], 'source_bytes': needle, 'evidence_kind': 'primary source inspection; no AST or execution claim'})
write('primary-source-fragments.json', fragments)
controls = read(AUTHOR / 'required-correction-controls.json')
assert len(controls) == 17 and all(r['executed'] is False for r in controls)
write('authentication.json', {'anchors': anchors, 'indexes': indexes, 'source14': source14,
    'protected_count': 630, 'native_disjoint_excluded_paths': sorted(native), 'lease_groups': {g: len(leases[g]) for g in groups},
    'lease_paths': paths, 'source_spans_verified': span_count, 'discovery_seed_paths': 192,
    'seed_is_authority': False, 'original26_preserved': True, 'preserved11': 11, 'new15': 15,
    'recipes': 18, 'replacements': 2, 'relation_variants': names, 'existing_bridges': 2,
    'offset_registration_witness': {'concrete_kind': None, 'closure_witness': None},
    'source_symbols_sha256': sha(ROOT / 'scripts/hybrid/source-symbols.php')})
write('protected-after.json', check_map(protected))
write('check-result.json', {'status': 'DETAIL_CHECKS_PASS_INTEGRATION_HELD', 'protected_inputs': 630,
    'correction_index': 21, 'original_detail_index': 28, 'review_index': 12, 'source14': 14,
    'proposed_disjoint_leases': 23, 'recipes': 18, 'replacements': 2, 'seed_paths': 192,
    'source_spans_verified': span_count, 'primary_source_fragments': len(fragments),
    'new_AST_checks': 0, 'new_mandatory_consumer_checks': 0, 'new_runtime_checks': 0,
    'product_boots': 0, 'native_builds': 0, 'resources_created': [], 'resource_cleanup': [],
    'actual_execution_acceptance': False, 'integration_publication': 'HELD'})
print(json.dumps({'status': 'DETAIL_CHECKS_PASS_INTEGRATION_HELD', 'protected_inputs': 630,
    'indexes': [21, 28, 12], 'source14': 14, 'disjoint_leases': 23, 'source_spans': span_count,
    'primary_fragments': len(fragments), 'new_AST_runtime_consumers': 0}))

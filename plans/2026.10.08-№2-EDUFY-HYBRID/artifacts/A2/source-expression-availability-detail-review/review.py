#!/usr/bin/env python3
"""Independent readonly detail checks. Never imports product or author scripts."""
from pathlib import Path
import hashlib
import json
import subprocess
from jsonschema import Draft202012Validator

ROOT = Path('/home/vostrikov/projects/edufy')
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
AUTHOR = PLAN / 'artifacts/A2/source-expression-availability-detail'
PEER = PLAN / 'artifacts/A2/contextual-di-executable-expression-recheck'
OUT = PLAN / 'artifacts/A2/source-expression-availability-detail-review'

def digest(data):
    return hashlib.sha256(data).hexdigest()

def read(path):
    return json.loads(path.read_bytes())

def write(name, data):
    (OUT / name).write_text(json.dumps(data, ensure_ascii=False, indent=2) + '\n')

def authenticate(mapping):
    for path, expected in mapping.items():
        assert digest((ROOT / path).read_bytes()) == expected, path
    return len(mapping)

def check_span(row):
    data = (ROOT / row['path']).read_bytes()
    assert digest(data) == row['sha256'], row['path']
    lo, hi = row.get('byte_span', row.get('call_span'))
    assert 0 <= lo < hi <= len(data)
    assert data[lo:hi] == row['source_bytes'].encode(), row

assert Path.cwd() == ROOT
git_root = subprocess.run(['git', 'rev-parse', '--show-toplevel'], capture_output=True, text=True, check=True).stdout.strip()
assert git_root == str(ROOT)
expected = {
    PLAN / 'execution/A2-source-expression-availability-detail.md': '584672cbcd30eee5c942f438bb41ce2fe11a5b55893d1d2bdf662b56a4656ba2',
    AUTHOR / 'terminal-result.json': 'f228b108dc58a6cb67d05f05ad30ff576cf0cf47193ec113f68b9719037529e3',
    AUTHOR / 'evidence-index.json': 'f1fe03595629a2f59249bbc06257747a20962c8fb4bb93f7cf953c9f1c723730',
}
assert all(digest(path.read_bytes()) == value for path, value in expected.items())
author_entries = authenticate(read(AUTHOR / 'evidence-index.json')['files'])
peer_entries = authenticate(read(PEER / 'evidence-index.json')['files'])
before = read(AUTHOR / 'inputs-before.json')
excluded = read(AUTHOR / 'final-protected-readback.json')['excluded_concurrent_native_observations']
assert set(excluded) == {'scripts/hybrid/build-native-authority.py', 'scripts/hybrid/test-native-build-record.py', 'scripts/hybrid/native-build-record.schema.json'}
protected = {path: sha for path, sha in before.items() if path not in excluded}
assert len(protected) == 577
authenticate(protected)
write('protected-before.json', protected)
write('authentication.json', {'cwd': str(ROOT), 'git_root': git_root, 'sealed_inputs': {str(p.relative_to(ROOT)): v for p,v in expected.items()}, 'author_index_entries': author_entries, 'peer_index_entries': peer_entries, 'protected_invariant_inputs': len(protected), 'excluded_native_observations': excluded, 'differences': []})

analysis = read(PEER / 'technical-stage-analysis.json')
author_analysis = read(PLAN / 'artifacts/A2/contextual-di-executable-expression-fix/final-technical-stage-analysis.json')
assert analysis['di'] == author_analysis['di']
authentic = read(PEER / 'technical-stage-protected-expressions.json')
rows = read(AUTHOR / 'sites26.json')
assert [r['original'] for r in rows] == authentic and len(rows) == 26
assert len({r['member_id'] for r in rows}) == 26
assert sum(r['prior_inventory'] == 'preserved11' for r in rows) == 11
assert sum(r['prior_inventory'] == 'new15' for r in rows) == 15
joins = []
for row in rows:
    original = row['original']
    check_span(original)
    assert analysis['di']['members'][row['member_id']] == {k:v for k,v in original.items() if k != 'source_bytes'}
    assert row['ordinary_site_joins'] == {key: analysis['sites'][key] for key in original['site_ids']}
    check_span(row['parent_source_inspection'])
    lo, hi = row['parent_source_inspection']['byte_span']
    assert lo <= original['call_span'][0] < original['call_span'][1] <= hi
    for descriptor in row['origin_source_descriptors']:
        check_span(descriptor)
    assert len(row['required_origin_symbols']) == len(row['origin_source_descriptors'])
    joins.append({'label': row['label'], 'member_id': row['member_id'], 'path': original['path'], 'sha256': original['sha256'], 'span': original['call_span'], 'site_ids': original['site_ids'], 'phase_is_design_annotation_not_fresh_ast_authority': row['phase'], 'treatment': row['proposed_treatment'], 'current_availability': False})
for name, count in [('origin-source-spans.json',58), ('declaration-source-spans.json',6)]:
    descriptors = read(AUTHOR / name)
    assert len(descriptors) == count
    for descriptor in descriptors:
        check_span(descriptor)
write('sites26-independent-joins.json', joins)

recipes = read(ROOT / 'architecture/composition/runtime-di-bindings.json')['recipes']
recipe_rows = read(AUTHOR / 'recipes18.json')
assert [r['recipe'] for r in recipe_rows] == recipes and len(recipes) == 18
assert {(r['id'],r['replaces']) for r in recipes if r['replaces']} == {('di.base.recipe.15','di.base.recipe.02'), ('di.base.recipe.16','di.base.recipe.07')}
for r in recipe_rows:
    recipe = r['recipe']
    check_span({**recipe['source'], 'call_span': recipe['call_span'], 'source_bytes': r['source_bytes']})
    matches = {key:value for key,value in analysis['di']['registrations'].items() if value['path'] == recipe['source']['path'] and value['call_span'] == recipe['call_span']}
    assert len(matches) == 1 and matches == r['registration_joins']
    registration = next(iter(matches.values()))
    for field in ['abstract','api','concrete','concrete_kind','enclosing_symbol','closure_witness','relay_sites']:
        assert recipe[field] == registration[field]
for bridge in read(AUTHOR / 'retained-bridges.json'):
    assert bridge['descriptor'] in analysis['di']['guard_bridges'].values()
write('recipe-bridge-checks.json', {'recipes': 18, 'replacements': 2, 'retained_bridges': 2, 'complete_recipe_bytes_and_registration_joins': True})

relation = read(AUTHOR / 'proposed-relation.schema.json')
origin = read(AUTHOR / 'proposed-origin.schema.json')
Draft202012Validator.check_schema(relation)
Draft202012Validator.check_schema(origin)
assert relation['$defs']['origin'] == origin['$defs']['origin']
mechanisms = [variant['properties']['mechanism']['const'] for variant in relation['oneOf'][1:]]
assert len(mechanisms) == len(set(mechanisms)) == 9
for variant in relation['oneOf'][1:]:
    assert variant['additionalProperties'] is False
    assert variant['properties']['contract']['additionalProperties'] is False
for bridge in read(AUTHOR / 'retained-bridges.json'):
    Draft202012Validator(relation).validate(bridge['descriptor'])
unavailable = [r['label'] for r in rows if r['proposed_treatment'].startswith('unsupported')]
assert unavailable == ['E01','E04','E08','E11','E13']
consumer = (ROOT / 'scripts/hybrid/source-di.py').read_text()
assert "require(row['dispatch'] != 'dynamic_static', 'Unresolved dynamic static DI dispatch unavailable')" in consumer
assert "for row in di['members'].values():" in consumer
report = (PLAN / 'execution/A2-source-expression-availability-detail.md').read_text()
assert '- unavailable: `reason` (closed genuine-unknown reasons; always denies).' in report
gap = read(AUTHOR / 'environment-origin-gap.json')
check_span(gap['source'])
assert gap['source']['path'] not in analysis['di']['files']
runtime = (ROOT / 'app/Runtime/RuntimeApplication.php').read_text()
assert runtime.index("'runtime_init'") < runtime.index("$this->afterResolving('auth'")
assert 'parent::__construct($basePath);' in runtime
container = (ROOT / 'vendor/laravel/framework/src/Illuminate/Container/Container.php').read_text()
assert 'public static function setInstance(?ContainerContract $container = null)' in container
assert 'return static::$instance = $container;' in container
assert 'return static::$instance ??= new static;' in container
write('feasibility-checks.json', {'schema_variants': mechanisms, 'schemas_well_formed': True, 'existing_bridge_shapes_retained': True, 'shape_is_not_semantic_admission': True, 'explicit_unavailable_rows': unavailable, 'current_consumer_checks_every_dynamic_row': True, 'proposed_unavailable_variant_always_denies': True, 'environment_actual_setup_span_authenticated': True, 'environment_origin_absent_stage13': True, 'AV_E_not_source_integration_prerequisite': True, 'blocking_finding': 'AV-D1'})
authenticate(protected)
write('protected-after.json', protected)
write('check-result.json', {'status': 'READONLY_CHECKS_PASS_DETAIL_FINDING_AV_D1', 'expression_rows':26, 'named_origin_spans':58, 'declaration_spans':6, 'recipes':18, 'replacements':2, 'author_hashes':author_entries, 'peer_hashes':peer_entries, 'immutable_inputs':577, 'new_AST_checks':0, 'mandatory_consumer_runs':0, 'runtime_checks':0, 'product_boots':0, 'resources_created':[], 'protected_input_differences':[]})
print('Readonly detail checks PASS: author28, peer205, invariant577, expression26, origin58, declaration6, recipe18, bridges2. Blocking design finding AV-D1.')

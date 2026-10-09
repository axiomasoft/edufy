from pathlib import Path
import importlib.util
import copy
import json
import hashlib
import sys
import types

repository = Path.cwd()
output = Path(__file__).resolve().parent
fixture = output / 'derived-fixture'
assert not fixture.exists(), 'Fresh bounded fixture required'
assert (output / 'isolation-preflight.json').is_file()
fixture.mkdir()
spec = importlib.util.spec_from_file_location('review_derived_artifacts', repository / 'scripts/hybrid/artifacts.py')
helper = importlib.util.module_from_spec(spec)
spec.loader.exec_module(helper)
hash_bytes = lambda value: hashlib.sha256(value).hexdigest()
initial_helper_hash = hash_bytes((repository / 'scripts/hybrid/artifacts.py').read_bytes())
rows = []
recipe_path = 'architecture/composition/runtime-di-bindings.json'
recipe_raw = (repository / recipe_path).read_bytes()
destination = fixture / recipe_path
destination.parent.mkdir(parents=True)
destination.write_bytes(recipe_raw)
(fixture / 'subject.php').write_bytes(b'<?php // inert fixture; never executed\n')
helper.committed = lambda revision, path: recipe_raw if path == recipe_path else (_ for _ in ()).throw(AssertionError('Unadmitted committed path'))

# Dependency injection supplies structural compiler output only for helper-state tests.
# This deliberately does not prove the actual compiler's audit or an owner stage.
class StructuralFixtureAPI:
    RECIPE_PATH = recipe_path
    scans = 0

    def scan_inputs(self, root, inventory, records):
        self.scans += 1
        return {'di': {'schema_version': 1, 'files': dict(inventory), 'fixture_records': sorted(records)},
                'php_files': {path: {'sha256': value} for path, value in inventory.items()}}

    def validate_recipes(self, recipes, analysis):
        assert len(recipes['recipes']) == 18
        assert analysis['di']['files']

    def audit_bytes(self, audit):
        return helper.canonical(audit) + b'\n'

    def derive_role_policy(self, analysis, selected, recipes):
        assert set(selected) == {'runtime', 'role', 'process', 'records'}
        return {'runtime': selected['runtime'], 'role': selected['role'],
                'records': sorted(selected['records']),
                'providers': selected['process']['providers'],
                'recipes': [recipe['id'] for recipe in recipes['recipes']]}

api = StructuralFixtureAPI()
prior = sys.modules.get('composition')
sys.modules['composition'] = types.SimpleNamespace(di_api=lambda: api)
subject = {'schema_version': 1, 'profiles': {'ai': {'modules': ['AiCore'], 'processes': {
    role: {'records': ['fixture.binding'], 'providers': ['fixture.Provider'],
           'di_admission': {'untrusted': 'prior derived bytes'}, 'other_runtime_semantics': {'available': False}}
    for role in ['http', 'worker', 'scheduler', 'console', 'realtime']
}}}, 'records': {'fixture.binding': {'id': 'fixture.binding', 'disposition': 'pending_capability',
                                   'capability': 'ai.business', 'source': {'path': 'subject.php', 'sha256': hash_bytes((fixture / 'subject.php').read_bytes())}}},
           'recipes': json.loads(recipe_raw)}
try:
    projected = helper.build_projection('composition', subject)
    expected = copy.deepcopy(subject)
    for process in expected['profiles']['ai']['processes'].values():
        process.pop('di_admission')
    assert projected == expected and subject['profiles']['ai']['processes']['http']['di_admission']['untrusted']
    rows.append({'case': 'actual.projection.only_derived_process_di_admission_omitted', 'result': 'pass'})
    for name, mutation in [
        ('record_capability', lambda value: value['records']['fixture.binding'].update({'capability': 'other.business'})),
        ('pending_disposition', lambda value: value['records']['fixture.binding'].update({'disposition': 'active'})),
        ('role_provider', lambda value: value['profiles']['ai']['processes']['http']['providers'].append('other.Provider')),
        ('owner_modules', lambda value: value['profiles']['ai']['modules'].append('Other')),
        ('recipe_semantics', lambda value: value['recipes']['recipes'][0].update({'abstract': 'other.Contract'})),
    ]:
        changed = copy.deepcopy(subject)
        mutation(changed)
        assert helper.canonical(helper.build_projection('composition', changed)) != helper.canonical(projected)
        rows.append({'case': 'actual.projection.preserves_' + name, 'result': 'pass'})

    derived, audit = helper.derive_di_metadata(fixture, 'synthetic_committed_fixture', subject)
    for role, process in derived['profiles']['ai']['processes'].items():
        admission = process['di_admission']
        assert set(admission) == {'schema_version', 'audit', 'policy_sha256', 'recipes_sha256'}
        assert admission['audit'] == {'path': 'runtime/di-admission.json', 'sha256': hash_bytes(audit)}
        assert admission['recipes_sha256'] == hash_bytes(recipe_raw)
        assert process['other_runtime_semantics'] == {'available': False}
    assert subject['profiles']['ai']['processes']['http']['di_admission'] == {'untrusted': 'prior derived bytes'}
    assert len({process['di_admission']['policy_sha256'] for process in derived['profiles']['ai']['processes'].values()}) == 5
    rows.append({'case': 'actual.derive.replaces_all5_role_metadata_preserves_input_semantics', 'result': 'pass'})
    repeated, repeated_audit = helper.derive_di_metadata(fixture, 'synthetic_committed_fixture', subject)
    assert repeated == derived and repeated_audit == audit and api.scans == 1
    rows.append({'case': 'actual.derive.same_immutable_input_cache_repeat_equal', 'result': 'pass'})
    changed_role = copy.deepcopy(subject)
    changed_role['profiles']['ai']['processes']['worker']['providers'] = ['fixture.OtherProvider']
    updated, role_audit = helper.derive_di_metadata(fixture, 'synthetic_committed_fixture', changed_role)
    assert api.scans == 1 and role_audit == audit
    assert updated['profiles']['ai']['processes']['worker']['di_admission']['policy_sha256'] != derived['profiles']['ai']['processes']['worker']['di_admission']['policy_sha256']
    assert updated['profiles']['ai']['processes']['http']['di_admission'] == derived['profiles']['ai']['processes']['http']['di_admission']
    rows.append({'case': 'actual.derive.cache_recomputes_actual_role_policy', 'result': 'pass'})
    (fixture / 'subject.php').write_bytes(b'<?php // changed inert source\n')
    changed, changed_audit = helper.derive_di_metadata(fixture, 'synthetic_committed_fixture', subject)
    assert api.scans == 2 and changed_audit != audit
    rows.append({'case': 'actual.derive.php_byte_change_invalidates_audit_cache', 'result': 'pass'})
    destination.write_bytes(recipe_raw + b' ')
    try:
        helper.derive_di_metadata(fixture, 'synthetic_committed_fixture', subject)
        raise AssertionError('Changed recipe accepted')
    except ValueError as error:
        assert str(error) == 'Committed DI recipes differ'
        rows.append({'case': 'actual.derive.recipe_raw_byte_tamper_rejected', 'result': 'pass'})
    destination.write_bytes(recipe_raw)
finally:
    if prior is None:
        sys.modules.pop('composition', None)
    else:
        sys.modules['composition'] = prior
assert hash_bytes((repository / 'scripts/hybrid/artifacts.py').read_bytes()) == initial_helper_hash, 'Root helper changed during finite test'
(output / 'derived-helper-results.json').write_text(json.dumps({'status': 'bounded_helper_state_checks_pass',
    'helper_sha256': initial_helper_hash, 'compiler_dependency': 'explicit structural fixture API; actual compiler not exercised',
    'source_stage_acceptance': False, 'product_autoload': False, 'db': False, 'composer': False, 'cases': rows}, indent=2) + '\n')
print(json.dumps({'cases': len(rows), 'result': 'pass', 'actual_compiler_exercised': False, 'product_autoload': False}))

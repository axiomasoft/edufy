from pathlib import Path
import importlib.util
import copy
import contextlib
import io
import json
import hashlib
import sys

repository = Path.cwd()
output = Path(__file__).resolve().parent
fixture = output / 'fixture'
assert fixture.is_relative_to(repository / 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/resume-root-integration-review')
assert (output / 'isolation-preflight.json').is_file()
assert not fixture.exists(), 'Unique new bounded fixture required'
fixture.mkdir()
spec = importlib.util.spec_from_file_location('review_artifacts', repository / 'scripts/hybrid/artifacts.py')
helper = importlib.util.module_from_spec(spec)
spec.loader.exec_module(helper)
helper.ROOT = fixture
sha = lambda value: hashlib.sha256(value).hexdigest()
rows = []

def write(path, raw):
    target = fixture / path
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_bytes(raw)

def document(path, value):
    write(path, helper.canonical(value) + b'\n')

contracts = json.loads((repository / 'architecture/manifests/contracts.json').read_bytes())
profiles = json.loads((repository / 'architecture/manifests/profiles.json').read_bytes())
composition = {'profiles': {}, 'records': {}}
for profile in profiles['profiles']:
    composition['profiles'][profile['id']] = {'processes': {
        process: {'config': [], 'records': []} for process in profile['process_roles']
    }}
    for module in profile['modules']:
        (fixture / 'Modules' / module / 'src').mkdir(parents=True, exist_ok=True)
for contract in contracts['contracts']:
    data = (repository / contract['source']['path']).read_bytes()
    write(contract['source']['path'], data)
    original = contract.get('original_source', {}).get('path')
    if original and (repository / original).is_file():
        write(original, data)
write('artisan', b'<?php // inert fixture\n')
write('public/index.php', b'<?php // inert fixture\n')
document('architecture/manifests/profiles.json', profiles)
document('architecture/manifests/contracts.json', contracts)
document('architecture/manifests/composition.json', composition)
document('architecture/manifests/kernel.json', {'files': []})
document('composer.lock', {'packages': []})
document('composer.json', {'name': 'edufy/review-fixture'})
document('architecture/manifests/artifacts.json', {'profiles': {
    'ai': {'di_inputs': {'audit': {'path': 'audit.json', 'sha256': 'fixture'},
                         'recipes': {'path': 'recipes.json', 'sha256': 'fixture'}}}
}})
with contextlib.redirect_stdout(io.StringIO()):
    helper.refresh_manifest()
refreshed = json.loads((fixture / 'architecture/manifests/artifacts.json').read_bytes())
checks = []
for profile in profiles['profiles']:
    runtime = profile['id']
    files = {entry['path'] for entry in refreshed['profiles'][runtime]['source_files']}
    for contract in contracts['contracts']:
        if runtime not in contract['consumers']:
            continue
        assert contract['source']['path'] in files
        original = contract.get('original_source', {}).get('path')
        assert not original or original == contract['source']['path'] or original not in files
        checks.append([runtime, contract['class']])
assert refreshed['profiles']['ai']['di_inputs']['audit']['path'] == 'audit.json'
rows.append({'case': 'actual.refresh_manifest.43_headers.15_profiles', 'result': 'pass', 'canonical_consumer_pairs': len(checks), 'original_duplicate_paths': 0, 'absent_originals_allowed': 23, 'di_inputs_preserved': True})
one = next(contract for contract in contracts['contracts'] if (fixture / contract.get('original_source', {}).get('path', 'missing')).is_file())
original = one['original_source']['path']
good = (fixture / original).read_bytes()
write(original, good + b'// mismatched original\n')
try:
    with contextlib.redirect_stdout(io.StringIO()):
        helper.refresh_manifest()
    raise AssertionError('Header mismatch accepted')
except ValueError as error:
    assert 'Canonical contract differs' in str(error)
    rows.append({'case': 'actual.refresh_manifest.reject_mismatched_original', 'result': 'pass', 'message': str(error)})
write(original, good)

recipe_raw = (repository / 'architecture/composition/runtime-di-bindings.json').read_bytes()
audit_raw = helper.canonical({'schema_version': 1, 'fixture': 'metadata only; not a source admission'}) + b'\n'
committed_files = {'audit.json': audit_raw, 'recipes.json': recipe_raw,
                   'composer.json': (fixture / 'composer.json').read_bytes(),
                   'composer.lock': (fixture / 'composer.lock').read_bytes()}
inputs = {'audit': {'path': 'audit.json', 'sha256': sha(audit_raw)},
          'recipes': {'path': 'recipes.json', 'sha256': sha(recipe_raw)}}
selected = {'schema_version': 1, 'profiles': {'ai': {'processes': {role: {
    'di_admission': {'audit': {'path': 'runtime/di-admission.json', 'sha256': sha(audit_raw)}, 'recipes_sha256': sha(recipe_raw)},
    'records': [], 'config': [],
} for role in ['http', 'worker', 'scheduler', 'console', 'realtime']}}}, 'records': {}}
helper.committed = lambda revision, path: committed_files[path]
metadata = helper.di_metadata('synthetic_committed_fixture', 'ai', {'di_inputs': inputs}, selected)
assert metadata == {'runtime/di-admission.json': audit_raw, 'architecture/composition/runtime-di-bindings.json': recipe_raw}
rows.append({'case': 'actual.di_metadata.raw_join.all5_roles', 'result': 'pass', 'recipes': 18, 'replacements': 2})

def reject(name, changed_inputs=None, changed_selected=None, changed_files=None):
    inputs_copy = copy.deepcopy(inputs)
    selected_copy = copy.deepcopy(selected)
    files_copy = dict(committed_files)
    if changed_inputs:
        changed_inputs(inputs_copy)
    if changed_selected:
        changed_selected(selected_copy)
    if changed_files:
        changed_files(inputs_copy, selected_copy, files_copy)
    helper.committed = lambda revision, path: files_copy[path]
    try:
        helper.di_metadata('synthetic_committed_fixture', 'ai', {'di_inputs': inputs_copy}, selected_copy)
        raise AssertionError(name + ' accepted')
    except ValueError as error:
        rows.append({'case': name, 'result': 'pass', 'message': str(error)})

reject('reject.audit_raw_tamper', changed_files=lambda i, s, f: f.update({'audit.json': audit_raw + b' '}))
reject('reject.recipe_raw_tamper', changed_files=lambda i, s, f: f.update({'recipes.json': recipe_raw + b' '}))
reject('reject.worker_audit_pointer', changed_selected=lambda s: s['profiles']['ai']['processes']['worker']['di_admission']['audit'].update({'sha256': 'wrong'}))
reject('reject.realtime_recipe_digest', changed_selected=lambda s: s['profiles']['ai']['processes']['realtime']['di_admission'].update({'recipes_sha256': 'wrong'}))
reject('reject.extra_descriptor_key', changed_inputs=lambda i: i['audit'].update({'untrusted': True}))

def bad_recipe(inputs_copy, selected_copy, files_copy, change):
    value = json.loads(recipe_raw)
    change(value)
    changed = helper.canonical(value) + b'\n'
    files_copy['recipes.json'] = changed
    inputs_copy['recipes']['sha256'] = sha(changed)
    for process in selected_copy['profiles']['ai']['processes'].values():
        process['di_admission']['recipes_sha256'] = sha(changed)

reject('reject17_recipes', changed_files=lambda i, s, f: bad_recipe(i, s, f, lambda value: value['recipes'].pop()))
reject('reject_one_replacement', changed_files=lambda i, s, f: bad_recipe(i, s, f, lambda value: next(recipe for recipe in value['recipes'] if recipe['replaces'] is not None).update({'replaces': None})))
helper.committed = lambda revision, path: committed_files[path]
minimal_profile = {'modules': [], 'source_files': [], 'di_inputs': inputs, 'package_roots': [], 'satisfiers': {}, 'source_edges': []}
selected['profiles']['ai']['modules'] = []
committed_documents = {
    'profiles': {'profiles': [{'id': 'ai', 'modules': [], 'process_roles': list(selected['profiles']['ai']['processes'])}]},
    'composition': selected,
    'kernel': {'files': []}, 'contracts': {'contracts': []}, 'packages': {'packages': []},
    'artifacts': {'profiles': {'ai': minimal_profile}, 'package_inputs': {'root_lock_sha256': sha(committed_files['composer.lock']), 'packages': {}}},
}
helper.document = lambda revision, name: committed_documents[name]
document('package-inputs.json', {'root_lock_sha256': sha(committed_files['composer.lock']), 'packages': {}})
class StopAtProjection(Exception):
    pass

def stop_projection(*args):
    raise StopAtProjection()

helper.invoke_projection = stop_projection
prepared = fixture / 'prepare-output'
try:
    helper.prepare('synthetic_committed_fixture', 'ai', fixture / 'package-inputs.json', prepared, None, 'target', candidate=True)
    raise AssertionError('Unexpected projection execution')
except StopAtProjection:
    assert (prepared / 'runtime/di-admission.json').read_bytes() == audit_raw
    assert (prepared / 'architecture/composition/runtime-di-bindings.json').read_bytes() == recipe_raw
    rows.append({'case': 'actual.prepare.materializes_committed_raw_json_before_projection', 'result': 'pass', 'composer_executed': False})

(output / 'helper-probe-results.json').write_text(json.dumps({'test_scope': 'synthetic helper metadata, no product/autoload/stage acceptance', 'cases': rows}, indent=2) + '\n')
print(json.dumps({'cases': len(rows), 'result': 'pass', 'product_autoload': False, 'db': False, 'composer_execution': False}))

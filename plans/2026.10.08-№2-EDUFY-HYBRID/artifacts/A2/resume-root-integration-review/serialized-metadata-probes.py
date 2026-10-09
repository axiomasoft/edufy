from pathlib import Path
import importlib.util
import json
import hashlib
import shutil
import sys

root = Path.cwd()
output = Path(__file__).resolve().parent
subject = root / 'storage/hybrid/a2-resume-stages-20261009/community-preparation-2'
scratch = root / 'storage/hybrid/a2-resume-root-integration-review'
clone = scratch / 'community-metadata-fixture'
assert scratch.is_dir() and clone.is_dir(), 'Reuse only existing bounded review clone'
expected_helper = 'df1176e5ebf7a79d4e2ef806dba6e9db085a9f0147865c5d22e6e3a3ad6c86f6'
sha = lambda raw: hashlib.sha256(raw).hexdigest()
assert sha((root / 'scripts/hybrid/artifacts.py').read_bytes()) == expected_helper
sys.path.insert(0, str(root / 'scripts/hybrid'))
spec = importlib.util.spec_from_file_location('integration_review_artifacts', root / 'scripts/hybrid/artifacts.py')
helper = importlib.util.module_from_spec(spec)
spec.loader.exec_module(helper)
before = helper.file_inventory(subject)
assert len(before) == 6461
assert not any(Path(path).name == '.env' or 'insiders' in (part.lower() for part in Path(path).parts) for path in before)
preflight = {'subject': str(subject.relative_to(root)), 'subject_artifact_sha256': before['artifact.json'],
             'scratch': str(scratch.relative_to(root)), 'fresh': False, 'reuse_existing_task_clone': True, 'source_subject_read_only': True,
             'mutations': 'only task-owned copied JSON/receipt files', 'no_product_or_generated_autoload': True,
             'db_or_services': False, 'compiler': 'actual pure structural AST scanner', 'helper_sha256': expected_helper}
(output / 'serialized-probe-preflight.json').write_text(json.dumps(preflight, indent=2) + '\n')
assert {p: h for p, h in helper.file_inventory(clone).items() if p.endswith('.php')} == {p: h for p, h in before.items() if p.endswith('.php')}, 'Existing clone source PHP changed'
assert helper._DI_ANALYSES == {}, 'Fresh process cache expected'
receipt = helper.read_json(clone / 'artifact.json')
revision = receipt['revision']
recipe_path = clone / 'architecture/composition/runtime-di-bindings.json'
recipe_path.parent.mkdir(parents=True, exist_ok=True)
recipe_raw = helper.committed(revision, 'architecture/composition/runtime-di-bindings.json')
recipe_path.write_bytes(recipe_raw)
rows = []

def rehash():
    current = helper.read_json(clone / 'artifact.json')
    composition = helper.read_json(clone / 'runtime/composition.json')
    files = helper.file_inventory(clone)
    files.pop('artifact.json')
    current['files'] = files
    current['composition_sha256'] = files['runtime/composition.json']
    current['process_composition_sha256'] = {role: helper.digest(helper.canonical({
        'process': process, 'records': {key: composition['records'][key] for key in process['records']},
    })) for role, process in composition['profiles']['community']['processes'].items()}
    helper.write_json(clone / 'artifact.json', current)

class InspectionBoundary(Exception):
    pass

def stop_inspection(*args):
    raise InspectionBoundary('No generated/product PHP loaded')

helper.invoke_projection = stop_inspection
try:
    composition = helper.read_json(clone / 'runtime/composition.json')
    derived, audit_raw = helper.derive_di_metadata(clone, revision, composition)
    helper.write_json(clone / 'runtime/composition.json', derived)
    (clone / 'runtime/di-admission.json').write_bytes(audit_raw)
    rehash()
    try:
        helper._verify_build_integrity(clone, _candidate=True)
        raise AssertionError('Unexpected product/inspection continuation')
    except InspectionBoundary:
        rows.append({'case': 'baseline.actual_staged_source_rederived_metadata', 'result': 'pass_to_inspection_boundary', 'audit_sha256': sha(audit_raw), 'source_acceptance': False})

    def rejected(name, mutation, expected):
        mutation()
        rehash()  # Give the tampered JSON a matching inventory receipt, rather than relying on a trivial hash mismatch.
        try:
            helper._verify_build_integrity(clone, _candidate=True)
            raise AssertionError('Tampered metadata accepted')
        except ValueError as error:
            assert expected in str(error), str(error)
            rows.append({'case': name, 'result': 'rejected_before_inspection', 'message': str(error), 'inventory_receipt_rehashed': True})

    rejected('serialized.audit_whitespace_swap', lambda: (clone / 'runtime/di-admission.json').write_bytes(audit_raw + b' '), 'Actual AST-derived DI metadata differs')
    (clone / 'runtime/di-admission.json').write_bytes(audit_raw)
    changed = json.loads(helper.canonical(derived))
    changed['profiles']['community']['processes']['http']['di_admission']['policy_sha256'] = changed['profiles']['community']['processes']['console']['di_admission']['policy_sha256']
    assert changed != derived
    rejected('serialized.http_policy_swapped_from_console', lambda: helper.write_json(clone / 'runtime/composition.json', changed), 'Actual AST-derived DI metadata differs')
    helper.write_json(clone / 'runtime/composition.json', derived)
    rejected('serialized.recipe_raw_stale', lambda: recipe_path.write_bytes(recipe_raw + b' '), 'Committed DI recipes differ')
    recipe_path.write_bytes(recipe_raw)
    rehash()
    assert helper.file_inventory(subject) == before, 'Original stage changed during review'
    assert sha((root / 'scripts/hybrid/artifacts.py').read_bytes()) == expected_helper
    result = {'status': 'actual_serialized_metadata_checks_pass', 'helper_sha256': expected_helper,
              'revision': revision, 'original_subject_unchanged': True, 'product_or_generated_autoload': False,
              'db': False, 'stage_source_acceptance': False, 'cases': rows}
except Exception as error:
    result = {'status': 'bounded_probe_blocked_or_failed', 'class': type(error).__name__, 'message': str(error),
              'helper_sha256': expected_helper, 'original_subject_unchanged': helper.file_inventory(subject) == before,
              'product_or_generated_autoload': False, 'db': False, 'stage_source_acceptance': False, 'cases': rows}
    raise
finally:
    (output / 'serialized-metadata-results.json').write_text(json.dumps(result, indent=2) + '\n')
print(json.dumps(result, indent=2))

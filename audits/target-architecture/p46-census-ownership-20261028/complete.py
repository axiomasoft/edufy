"""One-time source declarations and bounded generation, following 5dd73441."""

import hashlib
import importlib.util
import json
from pathlib import Path
import subprocess
import sys


sys.dont_write_bytecode = True
AUDIT = Path(__file__).resolve().parent
ROOT = AUDIT.parents[2]
if (AUDIT / 'inventory.json').exists():
    raise SystemExit('Already generated; run tests/test_ownership.py to verify.')
spec = importlib.util.spec_from_file_location('proof', AUDIT / 'tests/test_ownership.py')
proof = importlib.util.module_from_spec(spec)
spec.loader.exec_module(proof)


def generated():
    code = r'''
    require 'tools/bin/lib/workspace.php';
    $source = file_get_contents('tools/bin/workspace');
    eval('namespace EdufyTools;'.substr($source, strpos($source, 'function generatorDrift(')));
    echo json_encode(EdufyTools\manifests(EdufyTools\root()), JSON_THROW_ON_ERROR);
    '''
    return json.loads(subprocess.check_output(['php', '-r', code], cwd=ROOT, text=True))


def write_json(path, value):
    path.write_text(json.dumps(value, ensure_ascii=False, indent=2) + '\n')


ownership_path = 'architecture/manifests/data-ownership.json'
registry_path = 'architecture/manifests/modules.json'
ownership = proof.read_json(ownership_path)
registry = proof.read_json(registry_path)
before = generated()
baseline = {path: proof.unrelated(path, (ROOT / path).read_text()) for path in before}
baseline[ownership_path] = proof.unrelated(ownership_path, (ROOT / ownership_path).read_text())
prior_feature_count = proof.read_json('architecture/generated/modules/SchoolOrg.json')['tests']['Feature']
module = next(m for m in registry['modules'] if m['name'] == 'SchoolOrg')
assert proof.TABLE not in module['owns_tables']
assert not any(o['id'] in proof.OBJECTS for o in ownership['objects'])
assert not any(m['path'] == proof.MIGRATION for m in ownership['migrations'])
source = (ROOT / proof.MIGRATION).read_text()
sha = hashlib.sha256(source.encode()).hexdigest()
up = source.split('public function down()', 1)[0]
objects = []
for objid, parent in proof.OBJECTS.items():
    kind, name = objid.split(':', 1)
    token = name.rsplit('.', 1)[-1]
    # Literal DDL lines, not prefix inference or generated database names.
    line = next(n for n, text in enumerate(up.splitlines(), 1)
                if text.startswith(('CREATE ' + kind.upper() + ' ' + token,
                                    'CREATE OR REPLACE ' + kind.upper() + ' ' + token)))
    row = {
        'id': objid, 'name': name, 'kind': kind,
        'owner_module': 'SchoolOrg', 'owner_service': 'school', 'schema': 'school',
        'creator': {'migration_owner': 'SchoolOrg', 'path': proof.MIGRATION},
        'source': {'path': proof.MIGRATION, 'line': line, 'sha256': sha},
        'ownership_basis': 'owning module migration and canonical module/service declarations; not inferred from a prefix',
        'status': 'source_declared', 'owning_slice': 'P4',
        'availability': 'source-declared object; existence/applied migration state not queried',
    }
    if parent:
        row['parent_object'] = parent
    objects.append(row)
ownership['objects'].extend(objects)
ownership['migrations'].append({
    'path': proof.MIGRATION, 'sha256': sha, 'module': 'SchoolOrg', 'service': 'school',
    'origin': 'module', 'load_state': 'module_discovery', 'creates': list(proof.OBJECTS),
    'alters': [], 'references': ['table:org_schools'], 'candidates': [],
    'up_reachable_methods': ['up'], 'effect': 'schema',
})
module['owns_tables'].append(proof.TABLE)
assert not proof.validate(ownership, registry)
write_json(ROOT / ownership_path, ownership)
write_json(ROOT / registry_path, registry)
after = generated()
changed = []
for path, contents in after.items():
    if (ROOT / path).read_text() == contents:
        continue
    allowed = path in {
        'architecture/manifests/profiles.json', registry_path,
        'architecture/generated/dependencies.json', 'architecture/generated/modules/SchoolOrg.json',
        'apps/school/bootstrap/catalog/data-ownership.json', 'docs/03_Dev/design/19_MODULE_MAP.md',
    } or (path.startswith('apps/') and path.endswith('/bootstrap/catalog/modules.json'))
    if not allowed or proof.unrelated(path, contents) != baseline[path]:
        raise RuntimeError('Unexpected unrelated generated change: ' + path)
    (ROOT / path).write_text(contents)
    changed.append(path)
write_json(AUDIT / 'inventory.json', {
    'source_commit': '0ae6391092db9734a0039cb112d8332c11784675',
    'pattern_commit': '5dd73441660cb7e9e187f951b157505ba719142d',
    'purpose': 'Source declarations only; no database, grants, clients or cutover changed.',
    'migration': {'path': proof.MIGRATION, 'sha256': sha, 'creates': list(proof.OBJECTS)},
    'prior_feature_count': prior_feature_count,
    'unrelated_sha256': baseline,
    'generated_changed_paths': changed,
})
print(json.dumps({'objects': len(objects), 'generated_changed_paths': changed}, indent=2))

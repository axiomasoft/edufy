"""One-time scoped generation for the P4 ownership audit."""

from pathlib import Path
import hashlib
import importlib.util
import json
import re
import sys

sys.dont_write_bytecode = True
AUDIT = Path(__file__).resolve().parent
ROOT = AUDIT.parents[2]
if (AUDIT / 'inventory.json').exists():
    raise SystemExit('One-time generation already completed; run tests/test_ownership.py to verify it.')
spec = importlib.util.spec_from_file_location('proof', AUDIT / 'tests/test_ownership.py')
proof = importlib.util.module_from_spec(spec)
spec.loader.exec_module(proof)
ownership = proof.read_json('architecture/manifests/data-ownership.json')
registry = proof.read_json('architecture/manifests/modules.json')
modules = {m['name']: m for m in registry['modules']}
existing = {o['id']: o for o in ownership['objects']}
models = {
    'modules/ai/AiCore/src/Domain/Models/WireCommand.php': 'ai_wire_commands',
    'modules/ai/AiCore/src/Domain/Models/RunRequestAdmission.php': 'ai_run_request_admissions',
    'modules/school/Contingent/src/Domain/Models/StaffSanction.php': 'idt_staff_sanctions',
}
# Blueprint names: default names use Blueprint::createIndexName; named unique
# constraints retain the migration's literal name. Unnamed PK/CHECK constraints
# remain migration evidence, as in the existing manifest's limitations.
blueprints = {
    'ai_run_request_admissions': [('unique', 'ai_run_request_admissions_run_operation_id_unique', 20)],
    'gov_school_fact_backfills': [('unique', 'gov_school_fact_backfills_operation_id_unique', 29)],
    'mod_sanction_changes': [('index', 'mod_sanction_changes_school_id_sanction_id_position_index', 35)],
    'retention_policy_intents': [('index', 'retention_policy_intents_school_id_operation_id_index', 28)],
    'jrn_school_fact_publications': [('foreign key', 'jrn_school_fact_publications_school_id_foreign', 17), ('unique', 'jrn_school_fact_publications_request', 24)],
    'idt_staff_sanctions': [('index', 'idt_staff_sanctions_user_id_index', 19), ('index', 'idt_staff_sanctions_school_id_index', 20)],
    'idt_sanction_projection_runs': [('unique', 'idt_sanction_projection_runs_school_id_unique', 21)],
    'idt_sanction_projection_records': [('index', 'idt_sanction_projection_records_school_id_index', 40), ('index', 'idt_sanction_projection_records_user_id_index', 42)],
    'idt_reporting_source_observations': [('foreign key', 'idt_reporting_source_observations_school_id_foreign', 16), ('unique', 'idt_reporting_observation_revision', 24)],
    'jrn_reporting_source_observations': [('foreign key', 'jrn_reporting_source_observations_school_id_foreign', 16), ('unique', 'jrn_reporting_observation_revision', 24)],
}
inventory = {
    'purpose': 'Source declarations only; no database queried, grants changed or ownership transferred.',
    'historical_manifest_sha256': proof.digest(ownership),
    'ledger_sha256': {str(p.relative_to(ROOT)): hashlib.sha256(p.read_bytes()).hexdigest()
                      for p in sorted((ROOT / 'architecture/ledger').glob('*')) if p.is_file()},
    'model_tables': models,
    'migrations': [],
}
support = {
    '2026_10_26_200000_serialize_settings_change_sequences.php',
    '2026_10_27_200000_add_sanction_revision.php',
    '2026_10_27_220000_add_staff_sanction_restore_token.php',
    '2026_10_27_230000_preserve_staff_sanction_provenance_on_profile_updates.php',
    '2026_10_28_020000_add_retention_policy_intent_caller.php',
}
for path in sorted(ROOT.glob('modules/*/*/database/migrations/2026_10_2[678]*')):
    source = path.read_text()
    if 'Schema::create' not in source and path.name not in support:
        continue
    relative, module = str(path.relative_to(ROOT)), path.parts[-4]
    owner = modules[module]
    composer = json.loads((path.parents[2] / 'composer.json').read_text())['extra']['edufy']
    service = proof.read_json('apps/' + owner['service'] + '/service.json')
    assert (composer['module'], composer['service'], service['db']['schema']) == (module, owner['service'], owner['schema'])
    sha = hashlib.sha256(source.encode()).hexdigest()
    up = source.split('public function down()', 1)[0]
    migration = {'path': relative, 'module': module, 'objects': [], 'existing_objects': []}
    tables, seen = [], set()

    def add(kind, name, line, parent=None, constraint=None):
        objid = kind + ':' + name
        if objid in seen:
            return
        seen.add(objid)
        if objid in existing:
            row = existing[objid]
            assert (row['owner_module'], row['owner_service'], row['schema']) == (module, owner['service'], owner['schema'])
            migration['existing_objects'].append(objid)
            return
        row = {'id': objid, 'line': line}
        if parent:
            row['parent_object'] = 'table:' + parent
        if constraint:
            row['constraint_kind'] = constraint
        migration['objects'].append(row)

    def line_at(offset):
        return source.count('\n', 0, offset) + 1

    def resolve(token):
        if token in ['{$table}', '{$name}']:
            if module == 'Moderation':
                return 'mod_sanctions'
            if module == 'Contingent':
                return 'idt_staff_sanctions' if tables else 'idt_school_staff'
        return token

    for match in re.finditer(r"Schema::create\('([a-z_]+)'", up):
        tables.append(match[1])
        add('table', match[1], line_at(match.start()))
    for model, table in models.items():
        if 'new ' + Path(model).stem in up:
            tables.append(table)
            add('table', table, line_at(re.search(r'Schema::create\(', up).start()))
    for table in tables:
        for kind, name, line in blueprints.get(table, []):
            add('index' if kind == 'index' else 'constraint', name, line, table, None if kind == 'index' else kind)
    for match in re.finditer(r'\bCREATE\s+(?:OR REPLACE\s+)?FUNCTION\s+([a-z_]+)', up):
        add('function', match[1], line_at(match.start()))
    for match in re.finditer(r'\bCREATE\s+TRIGGER\s+([a-z_]+)\s+.*?\bON\s+([a-z_{}$]+)', up, re.S):
        if path.name == '2026_10_27_230000_preserve_staff_sanction_provenance_on_profile_updates.php':
            continue
        parents = ['set_values', 'set_definitions', 'set_scope_levels', 'set_scope_ancestry', 'retention_policy_intents'] if module == 'Platform' and match[2] == '{$table}' else [resolve(match[2])]
        for parent in parents:
            add('trigger', parent + '.' + match[1], line_at(match.start()), parent)
    for match in re.finditer(r'\bCREATE\s+INDEX\s+([a-z_]+)\s+ON\s+([a-z_]+)', up):
        add('index', match[1], line_at(match.start()), match[2])
    for match in re.finditer(r'\bALTER\s+TABLE\s+([a-z_{}$]+)\s+ADD\s+CONSTRAINT\s+([a-z_]+)\s+CHECK', up):
        add('constraint', match[2], line_at(match.start()), resolve(match[1]), 'check')
    migration['objects'].sort(key=lambda o: (o['line'], o['id']))
    inventory['migrations'].append(migration)
    for expected in migration['objects']:
        kind, name = expected['id'].split(':', 1)
        row = {
            'id': expected['id'], 'name': name, 'kind': kind,
            'owner_module': module, 'owner_service': owner['service'], 'schema': owner['schema'],
            'creator': {'migration_owner': module, 'path': relative},
            'source': {'path': relative, 'line': expected['line'], 'sha256': sha},
            'ownership_basis': 'owning module migration and canonical module/service declarations; not inferred from a prefix',
            'status': 'source_declared', 'owning_slice': 'P4',
            'availability': 'source-declared object; existence/applied migration state not queried',
        }
        for key in ['parent_object', 'constraint_kind']:
            if key in expected:
                row[key] = expected[key]
        ownership['objects'].append(row)
    alters = []
    if path.name == '2026_10_27_230000_preserve_staff_sanction_provenance_on_profile_updates.php':
        alters = ['trigger:idt_school_staff.idt_staff_invalidate_sanction_restore']
        next(o for o in ownership['objects'] if o['id'] == alters[0])['altering_migrations'] = [{'path': relative, 'sha256': sha}]
    elif not tables:
        alters = sorted({'table:' + resolve(m[1]) for m in re.finditer(r'ALTER\s+TABLE\s+([a-z_{}$]+)', up)})
        if 'new SchoolStaff' in up:
            alters.append('table:idt_school_staff')
    ownership['migrations'].append({
        'path': relative, 'sha256': sha, 'module': module, 'service': owner['service'],
        'origin': 'module', 'load_state': 'module_discovery',
        'creates': [o['id'] for o in migration['objects']] + migration['existing_objects'],
        'alters': alters,
        'references': (['table:org_schools'] if any(k == 'foreign key' for t in tables for k, _, _ in blueprints.get(t, [])) else [])
                      + (['function:set_change_seq_lock'] if path.name == '2026_10_28_010000_create_retention_policy_intents.php' else []),
        'candidates': [], 'up_reachable_methods': ['up'], 'effect': 'schema',
    })

# Hashes preserve the original ledger and unrelated generator drift without snapshots.
before = proof.generated()
inventory['generated_unrelated'] = {
    path: {'current': proof.unrelated(path, (ROOT / path).read_text(), inventory),
           'generated': proof.unrelated(path, text, inventory)} for path, text in before.items()
}
for migration in inventory['migrations']:
    for obj in migration['objects']:
        if obj['id'].startswith('table:'):
            table = obj['id'].split(':', 1)[1]
            assert table not in modules[migration['module']]['owns_tables']
            modules[migration['module']]['owns_tables'].append(table)
modules['Journal']['not_owned'].append('jrn_school_fact_publications')


def write_json(path, doc, indent=2):
    path.write_text(json.dumps(doc, ensure_ascii=False, indent=indent) + '\n')


write_json(ROOT / 'architecture/manifests/modules.json', registry)
write_json(ROOT / 'architecture/manifests/data-ownership.json', ownership)
write_json(AUDIT / 'inventory.json', inventory)
after = proof.generated()
for path, contents in after.items():
    if contents == before[path]:
        continue
    target = ROOT / path
    if path.endswith('/data-ownership.json'):
        actual, wanted = json.loads(target.read_text()), json.loads(contents)
        for key, idkey in [('objects', 'id'), ('migrations', 'path')]:
            old = {row[idkey] for row in json.loads(before[path])[key]}
            actual[key].extend(row for row in wanted[key] if row[idkey] not in old)
        write_json(target, actual)
    elif path.endswith('/modules.json'):
        actual = json.loads(target.read_text())
        wanted = {m['name']: m for m in json.loads(contents)['modules']}
        for row in actual['modules']:
            for key in ['owns_tables', 'not_owned']:
                row[key] = wanted[row['name']][key]
        write_json(target, actual)
    elif path.startswith('architecture/generated/modules/'):
        actual = json.loads(target.read_text())
        actual['owns_tables'] = json.loads(contents)['owns_tables']
        write_json(target, actual)
    elif path == 'docs/03_Dev/design/19_MODULE_MAP.md':
        def replace_row(match):
            row = json.loads(match[1])
            for key in ['owns_tables', 'not_owned']:
                row[key] = modules[row['name']][key]
            return '    ' + json.dumps(row, ensure_ascii=False) + match[2]
        target.write_text(re.sub(r'^    (\{"name": .*\})(,?)$', replace_row, target.read_text(), flags=re.M))
    else:
        raise RuntimeError('unexpected generated ownership path ' + path)
print(json.dumps({
    'migrations': len(inventory['migrations']),
    'objects': sum(len(m['objects']) for m in inventory['migrations']),
    'tables': sum(o['id'].startswith('table:') for m in inventory['migrations'] for o in m['objects']),
    'prior_generated_drift': [p for p, v in inventory['generated_unrelated'].items() if v['current'] != v['generated']],
}, indent=2))

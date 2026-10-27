"""Focused census declarations and preservation proof; no app boot or database."""

import copy
import hashlib
import json
from pathlib import Path
import re
import unittest


ROOT = Path(__file__).resolve().parents[4]
AUDIT = Path(__file__).resolve().parents[1]
MIGRATION = 'modules/school/SchoolOrg/database/migrations/2026_10_28_030000_create_org_school_census_generation.php'
TABLE = 'org_school_census_generation'
OPERATION = 'school.tenants.census'
OBJECTS = {
    'table:' + TABLE: None,
    'function:org_school_census_bump': None,
    'trigger:org_schools.org_school_census_mutation': 'table:org_schools',
    'function:org_school_census_custody': None,
    'trigger:' + TABLE + '.org_school_census_custody': 'table:' + TABLE,
    'trigger:' + TABLE + '.org_school_census_truncate': 'table:' + TABLE,
}


def read_json(path):
    return json.loads((ROOT / path).read_text())


def digest(value):
    return hashlib.sha256(json.dumps(value, sort_keys=True, ensure_ascii=False).encode()).hexdigest()


def unrelated(path, contents):
    """Hash everything except the exact census delta and generated source hash."""
    if path.endswith('.md'):
        match = re.search(r'```json\n(\{.*?\})\n```', contents, re.S)
        return digest([contents[:match.start(1)],
                       unrelated('architecture/manifests/modules.json', match[1]),
                       contents[match.end(1):]])
    doc = json.loads(contents)
    if path.endswith('/data-ownership.json'):
        doc['objects'] = [o for o in doc['objects'] if o['id'] not in OBJECTS]
        doc['migrations'] = [m for m in doc['migrations'] if m['path'] != MIGRATION]
    elif path.endswith('/modules.json'):
        doc['boundary_input'].pop('sha256')
        for module in doc['modules']:
            if module['name'] == 'SchoolOrg':
                module['owns_tables'] = [t for t in module['owns_tables'] if t != TABLE]
    elif path == 'architecture/manifests/profiles.json':
        doc['boundary_input'].pop('sha256')
    elif path == 'architecture/generated/modules/SchoolOrg.json':
        doc['owns_tables'] = [t for t in doc['owns_tables'] if t != TABLE]
        doc['handlers'] = [op for op in doc['handlers'] if op != OPERATION]
        doc['tests'].pop('Feature')
    elif path == 'architecture/generated/dependencies.json':
        node = doc['services']['school']['provides']
        node['http'] = [op for op in node['http'] if op != OPERATION]
    return digest(doc)


def validate(document, registry):
    errors = []
    module = next(m for m in registry['modules'] if m['name'] == 'SchoolOrg')
    source = (ROOT / MIGRATION).read_text()
    up = source.split('public function down()', 1)[0]
    sha = hashlib.sha256(source.encode()).hexdigest()
    for objid, parent in OBJECTS.items():
        matches = [o for o in document['objects'] if o['id'] == objid]
        if len(matches) != 1:
            errors.append('missing or duplicate ' + objid)
            continue
        row = matches[0]
        kind, name = objid.split(':', 1)
        literal = name.rsplit('.', 1)[-1]
        match = re.search(r'CREATE\s+(?:OR REPLACE\s+)?' + kind.upper() + r'\s+' + literal + r'\b', up)
        expected_source = {'path': MIGRATION, 'line': up.count('\n', 0, match.start()) + 1, 'sha256': sha}
        if (row['owner_module'], row['owner_service'], row['schema']) != ('SchoolOrg', 'school', 'school'):
            errors.append('owner mismatch ' + objid)
        if row.get('parent_object') != parent:
            errors.append('parent mismatch ' + objid)
        if row.get('source') != expected_source or row.get('creator') != {'migration_owner': 'SchoolOrg', 'path': MIGRATION}:
            errors.append('provenance mismatch ' + objid)
        if (row['kind'], row['name'], row['status']) != (kind, name, 'source_declared'):
            errors.append('classification mismatch ' + objid)
    if module['owns_tables'].count(TABLE) != 1:
        errors.append('table absent or duplicated in module registry')
    migrations = [m for m in document['migrations'] if m['path'] == MIGRATION]
    if len(migrations) != 1:
        errors.append('missing or duplicate migration')
    else:
        record = migrations[0]
        if (record['module'], record['service'], record['sha256']) != ('SchoolOrg', 'school', sha):
            errors.append('migration provenance mismatch')
        if len(record['creates']) != len(OBJECTS) or set(record['creates']) != set(OBJECTS):
            errors.append('migration creates mismatch')
        if record['references'] != ['table:org_schools'] or record['alters']:
            errors.append('migration relationships mismatch')
    return errors


class CensusOwnershipTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.document = read_json('architecture/manifests/data-ownership.json')
        cls.registry = read_json('architecture/manifests/modules.json')
        cls.inventory = json.loads((AUDIT / 'inventory.json').read_text())

    def test_exact_objects_and_provenance(self):
        self.assertEqual([], validate(self.document, self.registry))
        created = [o['id'] for o in self.document['objects'] if o.get('source', {}).get('path') == MIGRATION]
        self.assertCountEqual(OBJECTS, created)
        up = (ROOT / MIGRATION).read_text().split('public function down()', 1)[0]
        # No named constraint, standalone index or sequence is created here.
        self.assertEqual(6, len(re.findall(r'CREATE\s+(?:OR REPLACE\s+)?(?:TABLE|FUNCTION|TRIGGER)\s+', up)))
        self.assertNotRegex(up, r'CREATE\s+(?:INDEX|SEQUENCE)|\bCONSTRAINT\s+')
        composer = read_json('modules/school/SchoolOrg/composer.json')['extra']['edufy']
        self.assertEqual(('SchoolOrg', 'school', 'school'),
                         (composer['module'], composer['service'], read_json('apps/school/service.json')['db']['schema']))

    def test_negative_missing_each_object_and_registry_table(self):
        for objid in OBJECTS:
            with self.subTest(objid=objid):
                broken = copy.deepcopy(self.document)
                broken['objects'] = [o for o in broken['objects'] if o['id'] != objid]
                self.assertIn('missing or duplicate ' + objid, validate(broken, self.registry))
        registry = copy.deepcopy(self.registry)
        next(m for m in registry['modules'] if m['name'] == 'SchoolOrg')['owns_tables'].remove(TABLE)
        self.assertIn('table absent or duplicated in module registry', validate(self.document, registry))

    def test_negative_wrong_owner_parent_and_source(self):
        objid = 'trigger:org_schools.org_school_census_mutation'
        for field, value, error in [('owner_module', 'Contingent', 'owner'), ('owner_service', 'platform', 'owner'),
                                    ('schema', 'public', 'owner'), ('parent_object', 'table:' + TABLE, 'parent'),
                                    ('source', {'path': MIGRATION, 'line': 1, 'sha256': 'stale'}, 'provenance')]:
            with self.subTest(field=field):
                broken = copy.deepcopy(self.document)
                next(o for o in broken['objects'] if o['id'] == objid)[field] = value
                self.assertIn(error + ' mismatch ' + objid, validate(broken, self.registry))
        broken = copy.deepcopy(self.document)
        next(m for m in broken['migrations'] if m['path'] == MIGRATION)['creates'].append('index:invented_census_pkey')
        self.assertIn('migration creates mismatch', validate(broken, self.registry))

    def test_school_ownership_projections(self):
        slice_doc = read_json('apps/school/bootstrap/catalog/data-ownership.json')
        modules = {m['name'] for m in self.registry['modules'] if m['service'] == 'school'}
        self.assertEqual([o for o in self.document['objects'] if o['owner_module'] in modules], slice_doc['objects'])
        self.assertEqual([m for m in self.document['migrations'] if m['service'] == 'school'], slice_doc['migrations'])
        module = next(m for m in self.registry['modules'] if m['name'] == 'SchoolOrg')
        catalog = read_json('apps/school/bootstrap/catalog/modules.json')
        self.assertEqual(module, next(m for m in catalog['modules'] if m['name'] == 'SchoolOrg'))
        card = read_json('architecture/generated/modules/SchoolOrg.json')
        self.assertEqual(sorted(module['owns_tables']), card['owns_tables'])
        markdown = (ROOT / 'docs/03_Dev/design/19_MODULE_MAP.md').read_text()
        view = json.loads(re.search(r'```json\n(\{.*?\})\n```', markdown, re.S)[1])
        self.assertEqual(self.registry, view)

    def test_census_generated_metadata(self):
        operation = next(o for o in read_json('contracts/school/http/v1/operations.json')['operations'] if o['id'] == OPERATION)
        self.assertEqual('SchoolOrg\\Presentation\\Internal\\TenantCensusHandlers::read', operation['implemented_in'])
        card = read_json('architecture/generated/modules/SchoolOrg.json')
        self.assertIn(OPERATION, card['handlers'])
        features = list((ROOT / 'modules/school/SchoolOrg/tests/Feature').rglob('*'))
        self.assertEqual(sum(p.is_file() for p in features), card['tests']['Feature'])
        self.assertEqual(self.inventory['prior_feature_count'] + 1, card['tests']['Feature'])
        self.assertIn(OPERATION, read_json('apps/school/service.json')['provides']['http'])
        graph = read_json('architecture/generated/dependencies.json')
        self.assertIn(OPERATION, graph['services']['school']['provides']['http'])
        self.assertEqual('draft', operation['status'])
        self.assertEqual([], operation['ports'])

    def test_unrelated_records_preserved(self):
        for path, sha in self.inventory['unrelated_sha256'].items():
            with self.subTest(path=path):
                self.assertEqual(sha, unrelated(path, (ROOT / path).read_text()))


if __name__ == '__main__':
    unittest.main(verbosity=2)

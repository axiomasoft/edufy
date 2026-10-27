"""Focused P4 source-declaration proof; no application boot or database access."""

import copy
import hashlib
import json
from pathlib import Path
import re
import subprocess
import unittest


ROOT = Path(__file__).resolve().parents[4]
AUDIT = Path(__file__).resolve().parents[1]


def read_json(path):
    return json.loads((ROOT / path).read_text())


def digest(value):
    return hashlib.sha256(json.dumps(value, sort_keys=True, ensure_ascii=False).encode()).hexdigest()


def generated():
    # Load the existing generator's function declarations without executing its CLI.
    code = r'''
    require 'tools/bin/lib/workspace.php';
    $source = file_get_contents('tools/bin/workspace');
    eval('namespace EdufyTools;'.substr($source, strpos($source, 'function generatorDrift(')));
    echo json_encode(EdufyTools\manifests(EdufyTools\root()), JSON_THROW_ON_ERROR);
    '''
    return json.loads(subprocess.check_output(['php', '-r', code], cwd=ROOT, text=True))


def validate(document, registry, inventory):
    errors = []
    modules = {m['name']: m for m in registry['modules']}
    objects = {}
    for row in document['objects']:
        objects.setdefault(row['id'], []).append(row)
    for migration in inventory['migrations']:
        module = migration['module']
        record = modules[module]
        for expected in migration['objects']:
            matches = objects.get(expected['id'], [])
            if len(matches) != 1:
                errors.append('missing or duplicate ' + expected['id'])
                continue
            row = matches[0]
            if (row['owner_module'], row['owner_service'], row['schema']) != (
                module, record['service'], record['schema']
            ):
                errors.append('owner mismatch ' + expected['id'])
            for key in ['parent_object', 'constraint_kind']:
                if row.get(key) != expected.get(key):
                    errors.append(key + ' mismatch ' + expected['id'])
            if expected['id'].startswith('table:') and row['name'] not in record['owns_tables']:
                errors.append('table absent from module registry ' + row['name'])
    if 'jrn_school_fact_publications' not in modules['Journal']['not_owned']:
        errors.append('Journal claims Analytics publication prefix')
    return errors


def unrelated(path, contents, inventory):
    """Normalize only this change's ownership fields to compare existing drift."""
    ids = {o['id'] for m in inventory['migrations'] for o in m['objects']}
    paths = {m['path'] for m in inventory['migrations']}
    if path.endswith('.json'):
        doc = json.loads(contents)
        if path.endswith('/data-ownership.json'):
            doc['objects'] = [o for o in doc['objects'] if o['id'] not in ids]
            doc['migrations'] = [m for m in doc['migrations'] if m['path'] not in paths]
        elif path.endswith('/modules.json'):
            for module in doc['modules']:
                module.pop('owns_tables', None)
                module.pop('not_owned', None)
        elif path.startswith('architecture/generated/modules/'):
            doc.pop('owns_tables', None)
        return digest(doc)
    if path == 'docs/03_Dev/design/19_MODULE_MAP.md':
        match = re.search(r'```json\n(\{.*?\})\n```', contents, re.S)
        doc = json.loads(match[1])
        for module in doc['modules']:
            module.pop('owns_tables', None)
            module.pop('not_owned', None)
        return digest([contents[:match.start(1)], doc, contents[match.end(1):]])
    return digest(contents)


class OwnershipTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.inventory = json.loads((AUDIT / 'inventory.json').read_text())
        cls.document = read_json('architecture/manifests/data-ownership.json')
        cls.registry = read_json('architecture/manifests/modules.json')
        cls.outputs = generated()

    def test_owners_and_registry(self):
        self.assertEqual([], validate(self.document, self.registry, self.inventory))
        modules = {m['name']: m for m in self.registry['modules']}
        for name in {m['module'] for m in self.inventory['migrations']}:
            module = modules[name]
            composer = read_json(str(Path(module['passport']).parent / 'composer.json'))['extra']['edufy']
            service = read_json('apps/' + module['service'] + '/service.json')
            self.assertEqual((name, module['service'], module['schema']),
                             (composer['module'], composer['service'], service['db']['schema']))

    def test_negative_missing_table_and_wrong_owner(self):
        broken = copy.deepcopy(self.document)
        broken['objects'] = [o for o in broken['objects'] if o['id'] != 'table:retention_policy_intents']
        self.assertIn('missing or duplicate table:retention_policy_intents', validate(broken, self.registry, self.inventory))
        broken = copy.deepcopy(self.document)
        next(o for o in broken['objects'] if o['id'] == 'table:jrn_school_fact_publications')['owner_module'] = 'Journal'
        self.assertIn('owner mismatch table:jrn_school_fact_publications', validate(broken, self.registry, self.inventory))

    def test_negative_prefix_overlap_and_missing_index(self):
        broken = copy.deepcopy(self.registry)
        next(m for m in broken['modules'] if m['name'] == 'Journal')['not_owned'].remove('jrn_school_fact_publications')
        self.assertIn('Journal claims Analytics publication prefix', validate(self.document, broken, self.inventory))
        broken = copy.deepcopy(self.document)
        broken['objects'] = [o for o in broken['objects'] if o['id'] != 'index:retention_policy_intent_active_guards']
        self.assertIn('missing or duplicate index:retention_policy_intent_active_guards', validate(broken, self.registry, self.inventory))

    def test_source_provenance_and_up_only(self):
        rows = {o['id']: o for o in self.document['objects']}
        migrations = {m['path']: m for m in self.document['migrations']}
        for migration in self.inventory['migrations']:
            path = migration['path']
            source = (ROOT / path).read_text()
            sha = hashlib.sha256(source.encode()).hexdigest()
            up = source.split('public function down()', 1)[0]
            record = migrations[path]
            self.assertEqual(sha, record['sha256'])
            self.assertEqual({o['id'] for o in migration['objects']} | set(migration['existing_objects']), set(record['creates']))
            for expected in migration['objects']:
                row = rows[expected['id']]
                self.assertEqual('source_declared', row['status'])
                self.assertEqual({'path': path, 'line': expected['line'], 'sha256': sha}, row['source'])
                self.assertEqual(path, row['creator']['path'])
                self.assertLessEqual(expected['line'], len(up.splitlines()))
                self.assertNotIn('rollback', row['name'])
                self.assertNotIn('requires_empty', row['name'])
            # The selected migrations use UUID or manually allocated integer keys.
            self.assertNotRegex(up, r'CREATE\s+SEQUENCE|->(?:id|increments|bigIncrements)\s*\(')
            for table in re.findall(r"Schema::create\('([a-z_]+)'", up):
                self.assertIn('table:' + table, record['creates'])
        for model, table in self.inventory['model_tables'].items():
            self.assertIn("Table(name: '" + table + "')", (ROOT / model).read_text())

    def test_generated_ownership_and_preserved_drift(self):
        modules = {m['name']: m for m in self.registry['modules']}
        ids = {o['id'] for m in self.inventory['migrations'] for o in m['objects']}
        paths = {m['path'] for m in self.inventory['migrations']}
        for path, expected in self.outputs.items():
            current = (ROOT / path).read_text()
            baseline = self.inventory['generated_unrelated'][path]
            self.assertEqual(baseline['current'], unrelated(path, current, self.inventory), path)
            self.assertEqual(baseline['generated'], unrelated(path, expected, self.inventory), path)
            if path.endswith('/data-ownership.json'):
                actual, wanted = json.loads(current), json.loads(expected)
                self.assertEqual([o for o in wanted['objects'] if o['id'] in ids], [o for o in actual['objects'] if o['id'] in ids], path)
                self.assertEqual([m for m in wanted['migrations'] if m['path'] in paths], [m for m in actual['migrations'] if m['path'] in paths], path)
            elif path.endswith('/modules.json'):
                for row in json.loads(current)['modules']:
                    self.assertEqual(modules[row['name']]['owns_tables'], row['owns_tables'], path)
                    self.assertEqual(modules[row['name']]['not_owned'], row['not_owned'], path)
            elif path.startswith('architecture/generated/modules/'):
                actual, wanted = json.loads(current), json.loads(expected)
                self.assertEqual(wanted['owns_tables'], actual['owns_tables'], path)
            elif path == 'docs/03_Dev/design/19_MODULE_MAP.md':
                actual = json.loads(re.search(r'```json\n(\{.*?\})\n```', current, re.S)[1])
                for row in actual['modules']:
                    self.assertEqual(modules[row['name']]['owns_tables'], row['owns_tables'])
                    self.assertEqual(modules[row['name']]['not_owned'], row['not_owned'])

    def test_historical_records_and_ledgers_unchanged(self):
        ids = {o['id'] for m in self.inventory['migrations'] for o in m['objects']}
        paths = {m['path'] for m in self.inventory['migrations']}
        historical = copy.deepcopy(self.document)
        historical['objects'] = [o for o in historical['objects'] if o['id'] not in ids]
        historical['migrations'] = [m for m in historical['migrations'] if m['path'] not in paths]
        self.assertEqual(self.inventory['historical_manifest_sha256'], digest(historical))
        for path, sha in self.inventory['ledger_sha256'].items():
            self.assertEqual(sha, hashlib.sha256((ROOT / path).read_bytes()).hexdigest(), path)


if __name__ == '__main__':
    unittest.main(verbosity=2)

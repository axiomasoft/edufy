#!/usr/bin/env python3
"""Portable legacy checker regressions; no live plan, DB or service runtime."""

import hashlib
import io
import json
import re
import shutil
import subprocess
import sys
import tarfile
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
FIXTURE = ROOT / 'scripts/fixtures/legacy-readiness'
CARRY = ROOT / 'scripts/check-carry-forward.sh'
READINESS = ROOT / 'scripts/check-plan-readiness.py'
MANIFEST_HASH = '6a7244d1a06721420646e0e39e1a4873e18caba5eb9d8082b31e43b5efd3b137'
ARCHIVE_HASH = 'f908cd616176739779b92eec6cb61e7f8effc53cfcecf46540d15bef3b808c15'


def run(*args):
    return subprocess.run(args, text=True, capture_output=True)


class CarryForwardTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='edufy-carry-fixture-')
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        (self.root / 'scripts/fixtures/legacy-canon').mkdir(parents=True)
        (self.root / 'docs').mkdir()
        shutil.copy2(CARRY, self.root / 'scripts/check-carry-forward.sh')
        self.manifest = self.root / 'scripts/fixtures/legacy-canon/MANIFEST.sha256'

    def check_file(self, original, current, destination, expected, exit_code=0, explicit=False):
        self.manifest.write_text(hashlib.sha256(original).hexdigest() + '  docs/original.md\n')
        if destination:
            target = self.root / destination
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(current)
        args = [str(self.manifest)] if explicit else []
        result = run('bash', str(self.root / 'scripts/check-carry-forward.sh'), *args)
        self.assertEqual(result.returncode, exit_code, result.stdout + result.stderr)
        self.assertIn(expected, result.stdout)
        self.assertFalse((self.root / 'plans').exists())

    def test_default_snapshot_is_exact_156_entry_manifest(self):
        data = (ROOT / 'scripts/fixtures/legacy-canon/MANIFEST.sha256').read_bytes()
        self.assertEqual(hashlib.sha256(data).hexdigest(), MANIFEST_HASH)
        self.assertEqual(len(data.splitlines()), 156)

    def test_ok_without_live_plan(self):
        self.check_file(b'same', b'same', 'docs/original.md', 'OK 1')

    def test_changed_and_explicit_manifest(self):
        self.check_file(b'old', b'new', 'docs/original.md', 'CHANGED 1', explicit=True)

    def test_byte_identical_move(self):
        self.check_file(b'same', b'same', 'docs/archive/moved.md', 'MOVED 1')

    def test_renamed_changed_warning(self):
        self.check_file(b'old', b'new', 'docs/archive/original.md', 'RENAMED 1')

    def test_missing_is_red(self):
        self.check_file(b'lost', b'', None, 'MISSING 1', exit_code=1)

    def test_absent_manifest_exit_two(self):
        result = run('bash', str(self.root / 'scripts/check-carry-forward.sh'))
        self.assertEqual(result.returncode, 2)
        result = run('bash', str(self.root / 'scripts/check-carry-forward.sh'), str(self.root / 'absent'))
        self.assertEqual(result.returncode, 2)


class ReadinessTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.temp = tempfile.TemporaryDirectory(prefix='edufy-readiness-base-')
        cls.base = Path(cls.temp.name)
        cls.meta = json.loads((FIXTURE / 'sources.json').read_text())
        with tarfile.open(FIXTURE / 'inputs.tar') as archive:
            for member in archive.getmembers():
                target = cls.base / member.name
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_bytes(archive.extractfile(member).read())
        shutil.copy2(FIXTURE / 'sources.json', cls.base / 'sources.json')

    @classmethod
    def tearDownClass(cls):
        cls.temp.cleanup()

    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='edufy-readiness-case-')
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name) / 'snapshot'
        shutil.copytree(self.base, self.root)
        self.plan = self.root / self.meta['logical_plan_root']

    def result(self, expected=0, message=None):
        process = run(sys.executable, str(READINESS), '--snapshot-root', str(self.root))
        self.assertEqual(process.returncode, expected, process.stdout + process.stderr)
        value = json.loads(process.stdout)
        self.assertEqual(set(value), {'items_total', 'remaining_specs_checked', 'required_paths_checked',
                                     'modules_checked', 'ownership_regressions', 'deferred_external_inputs', 'errors'})
        if message:
            self.assertIn(message, '\n'.join(value['errors']))
        return value

    def card(self, item='P2.1'):
        return self.plan / 'phases' / item.split('.')[0] / (item + '.md')

    def replace_field(self, name, value, item='P2.1'):
        card = self.card(item)
        text, count = re.subn(r'(\*\*' + re.escape(name) + r':\*\*)[\s\S]*?(?=\n\*\*|\Z)',
                             lambda m: m[1] + '\n' + value + '\n', card.read_text())
        self.assertEqual(count, 1)
        card.write_text(text)

    def registry(self, change):
        target = self.root / 'docs/03_Dev/design/19_MODULE_MAP.md'
        text = target.read_text()
        match = re.search(r'```json\n([\s\S]*?)```', text)
        registry = json.loads(match[1])
        change(registry['modules'])
        target.write_text(text[:match.start(1)] + json.dumps(registry) + '\n' + text[match.end(1):])

    def test_frozen_snapshot_hashes_and_original_contour(self):
        self.assertEqual(hashlib.sha256((FIXTURE / 'inputs.tar').read_bytes()).hexdigest(), ARCHIVE_HASH)
        self.assertEqual(self.meta['archive_sha256'], ARCHIVE_HASH)
        self.assertEqual(self.meta['source_commit'], 'fadaefe12edf3829a448e560554073ba345ef5b5')
        self.assertEqual(self.meta['source_tree'], '9dab506f1983430b6929b67e9c7d1076b16c5e7f')
        for source in self.meta['files']:
            data = (self.root / source['path']).read_bytes()
            self.assertEqual(hashlib.sha256(data).hexdigest(), source['sha256'])
            self.assertEqual(hashlib.sha1(b'blob ' + str(len(data)).encode() + b'\0' + data).hexdigest(), source['git_blob'])
        value = self.result()
        self.assertEqual([value[k] for k in ('items_total', 'remaining_specs_checked', 'required_paths_checked',
                                           'modules_checked', 'ownership_regressions')], [112, 95, 680, 21, 23])
        self.assertEqual(value['deferred_external_inputs'], [])
        default = run(sys.executable, str(READINESS))
        self.assertEqual(default.returncode, 0, default.stderr)
        self.assertEqual(json.loads(default.stdout), value)

    def test_missing_required_input(self):
        self.replace_field('Required Reads', '`docs/absent.md`')
        self.result(1, 'missing read docs/absent.md')

    def test_routing_duplicate_and_omission(self):
        target = self.plan / 'plan.md'
        old = target.read_text()
        row = next(l for l in old.splitlines() if re.match(r'^\| [^|]+ \| P\d+\.\d+ \|', l))
        target.write_text(old + '\n' + row + '\n')
        self.result(1, 'Routing must cover each item exactly once')
        target.write_text(old.replace(row, '', 1))
        self.result(1, 'Routing/item IDs differ')

    def test_every_card_field_is_mandatory(self):
        card = self.card()
        original = card.read_text()
        for name in ('Intent', 'Why', 'Scope Included', 'Scope Excluded', 'Inputs', 'Files', 'Required Reads',
                     'Implementation Rules', 'Code Guidance', 'Validation', 'Deliverables'):
            with self.subTest(field=name):
                card.write_text(original)
                self.replace_field(name, '')
                self.result(1, 'empty ' + name)

    def test_unresolved_owner_and_schema_producer(self):
        self.replace_field('Files', '<владелец ещё неизвестен>')
        self.result(1, 'unresolved owner')
        for placeholder in ('эпизод', 'носители', 'модели'):
            self.replace_field('Files', '<' + placeholder + ' неизвестны>')
            self.result(1, 'unresolved schema producer')

    def test_predecessor_relative_and_recorded_full_prefix(self):
        for field in ('Inputs', 'Required Reads'):
            for prefix in ('', self.meta['logical_plan_root'] + '/'):
                self.replace_field(field, '`' + prefix + 'phases/P1/P1.4.md`')
                self.result(1, 'reads predecessor spec that will be terminal')

    def test_same_and_later_phase_and_historical_skips(self):
        for target in ('phases/P2/P2.1.md', 'phases/P3/P3.1.md'):
            self.replace_field('Inputs', '`' + target + '`')
            self.replace_field('Required Reads', '`' + target + '`')
            self.result()
        self.card('P1.1').write_text('Historical completed input without current fields')
        for card in (self.plan / 'phases/P0').glob('P*.*.md'):
            card.write_text('Historical completed input without current fields')
        self.result()

    def test_selected_root_regex_is_escaped(self):
        selected = 'snapshots/legacy.+(frozen)'
        new_plan = self.root / selected
        new_plan.parent.mkdir(parents=True)
        self.plan.rename(new_plan)
        self.plan = new_plan
        metadata = dict(self.meta, logical_plan_root=selected)
        metadata['files'] = [dict(f, path=f['path'].replace(self.meta['logical_plan_root'], selected, 1))
                             for f in self.meta['files']]
        (self.root / 'sources.json').write_text(json.dumps(metadata))
        self.replace_field('Inputs', '`' + selected + '/phases/P1/P1.4.md`')
        self.result(1, 'reads predecessor spec that will be terminal')

    def test_explicit_chat_admission_deferral_still_observable(self):
        self.replace_field('Required Reads', '`config/chatom.php`', 'P10.9')
        value = self.result()
        self.assertEqual(value['deferred_external_inputs'], [self.meta['deferred_external_input']])
        self.assertFalse((self.root / 'config/chatom.php').exists())

    def test_module_cycle_and_order(self):
        self.registry(lambda modules: modules[0]['depends_on'].append(modules[-1]['name']))
        self.result(1, 'DAG/order:')

    def test_module_names_and_short_names(self):
        self.registry(lambda modules: modules[1].update(name=modules[0]['name'], module_short=modules[0]['module_short']))
        self.result(1, 'Module names must be unique (21)')
        self.result(1, 'module_short collision')

    def test_ambiguous_table_ownership(self):
        self.registry(lambda modules: next(m for m in modules if m['name'] != 'Platform')['owns_tables'].append('audit_log'))
        self.result(1, 'Ownership: audit_log:')

    def test_missing_producer_migration(self):
        target = self.card('P1.4')
        target.write_text(target.read_text().replace('create_audit_log_table.php', 'not_the_audit_migration.php'))
        self.result(1, 'no migration File for audit_log')

    def test_absent_and_malformed_explicit_snapshot_fail_closed(self):
        (self.root / 'sources.json').write_text('{}')
        self.result(1, 'invalid legacy snapshot')
        (self.root / 'sources.json').unlink()
        self.result(1, 'invalid legacy snapshot')

    def test_default_absent_corrupt_and_malformed_archives_fail_closed(self):
        tool_root = Path(self.temp.name) / 'tool'
        fixture = tool_root / 'fixtures/legacy-readiness'
        shutil.copytree(FIXTURE, fixture)
        tool = tool_root / 'check-plan-readiness.py'
        shutil.copy2(READINESS, tool)
        archive = fixture / 'inputs.tar'
        archive.unlink()
        result = run(sys.executable, str(tool))
        self.assertEqual(result.returncode, 1)
        archive.write_bytes(b'corrupt')
        result = run(sys.executable, str(tool))
        self.assertEqual(result.returncode, 1)
        metadata = dict(self.meta)
        metadata['archive_sha256'] = hashlib.sha256(archive.read_bytes()).hexdigest()
        (fixture / 'sources.json').write_text(json.dumps(metadata))
        result = run(sys.executable, str(tool))
        self.assertEqual(result.returncode, 1)
        archive.write_bytes((FIXTURE / 'inputs.tar').read_bytes())
        metadata = dict(self.meta)
        metadata['logical_plan_root'] = '../outside'
        (fixture / 'sources.json').write_text(json.dumps(metadata))
        result = run(sys.executable, str(tool))
        self.assertEqual(result.returncode, 1)

    def test_archive_member_hash_is_checked(self):
        tool_root = Path(self.temp.name) / 'tool'
        fixture = tool_root / 'fixtures/legacy-readiness'
        shutil.copytree(FIXTURE, fixture)
        tool = tool_root / 'check-plan-readiness.py'
        shutil.copy2(READINESS, tool)
        archive = fixture / 'inputs.tar'
        with tarfile.open(archive, 'w') as tar:
            for entry in self.meta['files']:
                data = (self.root / entry['path']).read_bytes()
                if entry == self.meta['files'][0]:
                    data += b'changed'
                member = tarfile.TarInfo(entry['path'])
                member.size = len(data)
                tar.addfile(member, io.BytesIO(data))
        metadata = dict(self.meta, archive_sha256=hashlib.sha256(archive.read_bytes()).hexdigest())
        (fixture / 'sources.json').write_text(json.dumps(metadata))
        result = run(sys.executable, str(tool))
        self.assertEqual(result.returncode, 1)
        self.assertIn('source digest mismatch', result.stdout)

    def test_archive_member_types_paths_and_duplicates_fail_closed(self):
        tool_root = Path(self.temp.name) / 'tool'
        fixture = tool_root / 'fixtures/legacy-readiness'
        shutil.copytree(FIXTURE, fixture)
        tool = tool_root / 'check-plan-readiness.py'
        shutil.copy2(READINESS, tool)
        archive = fixture / 'inputs.tar'
        for kind in ('symlink', 'traversal', 'duplicate'):
            with self.subTest(kind=kind):
                entries = [dict(entry) for entry in self.meta['files']]
                with tarfile.open(archive, 'w') as tar:
                    for index, entry in enumerate(entries):
                        data = (self.root / entry['path']).read_bytes()
                        if index == 0 and kind == 'traversal':
                            entry['path'] = '../outside'
                        member = tarfile.TarInfo(entry['path'])
                        if index == 0 and kind == 'symlink':
                            member.type = tarfile.SYMTYPE
                            member.linkname = '/outside'
                            tar.addfile(member)
                        else:
                            member.size = len(data)
                            tar.addfile(member, io.BytesIO(data))
                            if index == 0 and kind == 'duplicate':
                                tar.addfile(member, io.BytesIO(data))
                metadata = dict(self.meta, files=entries,
                                archive_sha256=hashlib.sha256(archive.read_bytes()).hexdigest())
                (fixture / 'sources.json').write_text(json.dumps(metadata))
                result = run(sys.executable, str(tool))
                self.assertEqual(result.returncode, 1)
                self.assertIn('invalid legacy snapshot', result.stdout)


if __name__ == '__main__':
    unittest.main(verbosity=2)

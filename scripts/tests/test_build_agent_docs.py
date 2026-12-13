#!/usr/bin/env python3
"""Agent entrypoint generation in disposable roots; no live source or services."""

import hashlib
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
GENERATOR = ROOT / 'scripts/build-agent-docs.sh'
GUIDELINES = ROOT / '.ai/guidelines'
HEADER = '<!-- generated from .ai/guidelines/agent-entrypoint.md by scripts/build-agent-docs.sh -->\n\n'
BOUNDARY = '<!-- edufy:agent-entrypoint:end -->\n'
HUB_START = '<!-- swissknifeman:hub:start -->'
HUB_END = '<!-- swissknifeman:hub:end -->'
HEALTH_END = '<!-- /maind:healthcheck -->'


def health_block(content):
    """Portable aicore.util.block.managed_block(content, marker) + newline.

    Hash the raw template, then rstrip only the emitted body. Different raw
    trailing whitespace can yield identical bodies and different owner hashes.
    """
    digest = hashlib.sha256(content.encode()).hexdigest()[:12]
    return (f'<!-- maind:healthcheck hash={digest} (managed by maind — do not edit manually) -->\n'
            f'{content.rstrip()}\n{HEALTH_END}\n')


class BuildAgentDocsTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='edufy-agent-docs-')
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        (self.root / 'scripts').mkdir()
        self.guidelines = self.root / '.ai/guidelines'
        self.guidelines.mkdir(parents=True)
        shutil.copy2(GENERATOR, self.root / 'scripts/build-agent-docs.sh')
        for name in ('agent-entrypoint.md', 'claude-hub.md', 'claude-memory.md'):
            shutil.copy2(GUIDELINES / name, self.guidelines / name)
        self.source = self.guidelines / 'agent-entrypoint.md'
        self.claude = self.root / 'CLAUDE.md'
        self.agents = self.root / 'AGENTS.md'
        stub = (self.guidelines / 'claude-hub.md').read_text().splitlines(keepends=True)
        # Existing native registry metadata is fixture data, never a bootstrap authority.
        self.hub = (HUB_START + '\n' + stub[0]
                    + '<!-- swissknifeman:registry sha=4a7f58cd2b84 skills=209 -->\n'
                    + ''.join(stub[1:]) + HUB_END + '\n')
        self.health = health_block((self.guidelines / 'claude-memory.md').read_text())

    def run_generator(self, *args, exit_code=0, message=None):
        process = subprocess.run(['bash', 'scripts/build-agent-docs.sh', *args],
                                 cwd=self.root, text=True, capture_output=True)
        self.assertEqual(process.returncode, exit_code, process.stdout + process.stderr)
        if message:
            self.assertIn(message, process.stderr)
        self.assertFalse((self.root / 'plans').exists())
        return process

    def contents(self):
        return {p.name: p.read_bytes() if p.exists() else None for p in (self.claude, self.agents)}

    def test_bootstrap_restores_private_memory_and_integration_guidance(self):
        self.run_generator()
        self.run_generator('--check')
        text = self.claude.read_text()
        for required in ('project:edufy', '`ns:*` or `global`', 'explicit cross-project request',
                         'when the scope is authorized', '48-hour default TTL', '72-hour maximum',
                         '800 characters', 'at most 8 live entries per scope', 'replaceable `active-handoff`',
                         'forget it when work finishes', 'Keep plans, decisions, progress,',
                         'commit history and durable rules in repository artifacts',
                         'Empty memory is normal', 'maind health --cwd', 'maind health --cwd --fix',
                         'A memory outage does not block ordinary repository work',
                         'maind graph --project edufy', 'skills and task-commands are connected natively',
                         'skiller status'):
            self.assertIn(required, text)
        self.assertEqual(text.count(HUB_START), 1)
        self.assertEqual(text.count(HEALTH_END), 1)
        self.assertNotIn('registry sha=', text)
        self.assertNotIn(HUB_START, self.agents.read_text())
        for path in (self.claude, self.agents):
            text = path.read_text()
            for required in ('modules/<service>/<Module>/', 'Laravel services in `apps/<service>/`',
                             'migration ledger', 'tools/bin/test', 'plans/ACTIVE.md', 'Start with scoped tests',
                             'Keep plans in the repository under `plans/`'):
                self.assertIn(required, text)

    def test_legacy_label_cleanup_preserves_native_sections_and_surroundings(self):
        source = self.source.read_text()
        old = source.replace('Laravel services in `apps/<service>/`', 'the root Laravel app was removed')
        self.assertNotEqual(old, source)
        tail = 'Local integration note.\n\n' + self.hub + '\nBetween owners.\n' + self.health + '\nUnrelated suffix.\r\n'
        self.claude.write_bytes((HEADER + old + tail).encode())
        self.agents.write_text(HEADER + old + 'Agent-specific note.\n')
        self.run_generator('--check', exit_code=1)
        self.run_generator()
        self.assertIn(self.hub.encode(), self.claude.read_bytes())
        self.assertIn(self.health.encode(), self.claude.read_bytes())
        self.assertEqual(self.claude.read_bytes(), (HEADER + source + BOUNDARY + tail).encode())
        self.assertTrue(self.agents.read_text().endswith('Agent-specific note.\n'))
        once = self.contents()
        self.run_generator('--check')
        self.run_generator()
        self.assertEqual(self.contents(), once)

    def test_native_updates_remain_authoritative_over_bootstrap_sources(self):
        self.run_generator()
        hub = self.hub.replace('4a7f58cd2b84 skills=209', 'abcdef012345 skills=210')
        content = (self.guidelines / 'claude-memory.md').read_text() + '\nNative owner update.\n'
        health = health_block(content)
        prefix = self.claude.read_text().split(BOUNDARY)[0] + BOUNDARY
        tail = '\nOwner note.\n' + health + '\n' + hub + '\nKeep this suffix.\n'
        self.claude.write_text(prefix + tail)
        for name in ('claude-hub.md', 'claude-memory.md'):
            with (self.guidelines / name).open('a') as file:
                file.write('New bootstrap guidance.\n')
        before = self.contents()
        self.run_generator('--check')
        self.run_generator()
        self.assertEqual(self.contents(), before)
        self.source.write_text(self.source.read_text().replace('# Edufy', '# Updated project'))
        self.run_generator('--check', exit_code=1)
        self.run_generator()
        self.assertEqual(self.claude.read_text().split(BOUNDARY)[1], tail)
        self.run_generator('--check')

    def test_missing_required_sections_are_stale_and_restored_individually(self):
        self.run_generator()
        prefix = self.claude.read_text().split(BOUNDARY)[0] + BOUNDARY
        for remaining in ('', self.hub, self.health):
            with self.subTest(remaining=remaining[:40]):
                self.claude.write_text(prefix + '\n' + remaining + '\nKeep note.\n')
                before = self.contents()
                self.run_generator('--check', exit_code=1)
                self.assertEqual(self.contents(), before)
                self.run_generator('write')
                text = self.claude.read_text()
                self.assertEqual(text.count(HUB_START), 1)
                self.assertEqual(text.count(HEALTH_END), 1)
                self.assertIn(remaining, text)
                self.assertIn('Keep note.', text)
                self.run_generator('--check')

    def test_native_template_whitespace_preserves_managed_bytes(self):
        # Leave room for both native blocks in the 2048-byte AGENTS.md fixture.
        self.source.write_text('# Edufy\n')
        self.run_generator()
        body = (self.guidelines / 'claude-memory.md').read_text().rstrip()
        endings = ('', '\n', '\n\n', ' \t\r\n', '\u00a0\u2003\n')
        for content in (body, '\n  Native owner update.  \n\tKeep internal whitespace.\n' + body):
            hashes = set()
            for ending in endings:
                with self.subTest(native_update=content != body, ending=repr(ending)):
                    raw = content + ending
                    health = health_block(raw)
                    digest = hashlib.sha256(raw.encode()).hexdigest()[:12]
                    hashes.add(digest)
                    self.assertIn('hash=' + digest, health)
                    self.assertEqual(health.split('\n', 1)[1], content + '\n' + HEALTH_END + '\n')
                    tail = '\nOwner note.\r\n' + health + '\n' + self.hub + '\nKeep suffix.\r\n'
                    for path in (self.claude, self.agents):
                        path.write_bytes((HEADER + self.source.read_text() + BOUNDARY + tail).encode())
                    before = self.contents()
                    self.run_generator('--check')
                    self.assertEqual(self.contents(), before)
                    for _ in range(2):
                        self.run_generator()
                        self.run_generator('--check')
                        self.assertEqual(self.contents(), before)
            self.assertEqual(len(hashes), len(endings))

    def test_bootstrap_raw_whitespace_and_known_hash_tampering(self):
        path = self.guidelines / 'claude-memory.md'
        body = path.read_text().rstrip()
        for ending in ('', '\n', '\n\n', ' \t\r\n', '\u00a0\u2003\n'):
            with self.subTest(ending=repr(ending)):
                raw = body + ending
                path.write_bytes(raw.encode())
                for generated in (self.claude, self.agents):
                    generated.unlink(missing_ok=True)
                self.run_generator()
                self.assertIn(health_block(raw).encode(), self.claude.read_bytes())
                before = self.contents()
                self.run_generator('--check')
                self.run_generator()
                self.assertEqual(self.contents(), before)
                # This hash identifies the raw bootstrap we actually possess;
                # binding it to a different body is detectable without guessing
                # which whitespace a native owner may have stripped.
                self.claude.write_bytes(before['CLAUDE.md'].replace(b'project:edufy', b'global'))
                tampered = self.contents()
                for mode in ('--check', 'write'):
                    self.run_generator(mode, exit_code=1)
                    self.assertEqual(self.contents(), tampered)

    def test_malformed_or_tampered_managed_sections_fail_without_writes(self):
        self.run_generator()
        prefix = self.claude.read_text().split(BOUNDARY)[0] + BOUNDARY
        malformed = [
            self.hub.replace(HUB_END, ''),
            self.hub + self.hub,
            self.hub.replace(':start -->', ':start --'),
            HUB_START + '\n\n' + HUB_END,
            self.health.replace(HEALTH_END, ''),
            self.health.replace('project:edufy', 'global'),
            self.health + self.health,
            self.health.replace('hash=', 'digest='),
            self.health.replace('hash=', 'hash=g'),
            self.health.replace('managed by maind', 'managed by another-owner'),
            health_block(''),
            health_block(' \t\n'),
            self.health.replace('\n' + HEALTH_END, ' \t\n' + HEALTH_END),
            self.health.replace('\n' + HEALTH_END, '\n\n' + HEALTH_END),
            self.hub.replace(HUB_END, self.health + HUB_END),
            self.health.replace(HEALTH_END, self.hub + HEALTH_END),
        ]
        for index, tail in enumerate(malformed):
            with self.subTest(case=index):
                self.claude.write_text(prefix + '\n' + tail)
                before = self.contents()
                for mode in ('--check', 'write'):
                    self.run_generator(mode, exit_code=1)
                    self.assertEqual(self.contents(), before)

    def test_stale_or_missing_generated_views_are_detected_read_only(self):
        self.run_generator()
        originals = self.contents()
        for path in (self.agents, self.claude):
            for value in (None, originals[path.name].replace(b'# Edufy', b'# Stale')):
                with self.subTest(path=path.name, missing=value is None):
                    if value is None:
                        path.unlink()
                    else:
                        path.write_bytes(value)
                    before = self.contents()
                    self.run_generator('--check', exit_code=1)
                    self.assertEqual(self.contents(), before)
                    self.run_generator()
                    self.run_generator('--check')

    def test_duplicate_or_ambiguous_generated_boundary_fails_safely(self):
        self.run_generator()
        for text in (self.claude.read_text() + BOUNDARY, HEADER + 'Unknown legacy body.\n' + self.hub):
            self.claude.write_text(text)
            before = self.contents()
            for mode in ('--check', 'write'):
                self.run_generator(mode, exit_code=1)
                self.assertEqual(self.contents(), before)

    def test_source_byte_limit_and_original_cli_errors(self):
        capacity = 2048 - len((HEADER + BOUNDARY).encode())
        self.source.write_text('é' * (capacity // 2) + 'x' * (capacity % 2))
        self.run_generator()
        self.run_generator('--check')
        self.assertEqual(len(self.agents.read_bytes()), 2048)
        before = self.contents()
        self.source.write_text('é' * 1024)
        self.run_generator(exit_code=1, message='Generated AGENTS.md exceeds L0 budget')
        self.assertEqual(self.contents(), before)
        self.source.write_text('é' * 1024 + '\n')
        for mode in ('write', '--check'):
            self.run_generator(mode, exit_code=1, message='Entrypoint is too large: 2049 > 2048 bytes')
            self.assertEqual(self.contents(), before)
        self.source.unlink()
        self.run_generator('--check', exit_code=1, message='Missing source:')
        self.assertEqual(self.contents(), before)
        self.source.write_text('# Small source\n')
        self.run_generator('--unknown', exit_code=2, message='[--check]')
        self.assertEqual(self.contents(), before)

    def test_missing_empty_or_malformed_bootstrap_input_fails_without_writes(self):
        for name in ('claude-hub.md', 'claude-memory.md'):
            path = self.guidelines / name
            original = path.read_bytes()
            for value in (None, b'', b'<!-- maind:healthcheck truncated -->\n'):
                with self.subTest(path=name, value=value):
                    if value is None:
                        path.unlink()
                    else:
                        path.write_bytes(value)
                    for mode in ('write', '--check'):
                        self.run_generator(mode, exit_code=1)
                        self.assertEqual(self.contents(), {'CLAUDE.md': None, 'AGENTS.md': None})
                    path.write_bytes(original)


if __name__ == '__main__':
    unittest.main(verbosity=2)

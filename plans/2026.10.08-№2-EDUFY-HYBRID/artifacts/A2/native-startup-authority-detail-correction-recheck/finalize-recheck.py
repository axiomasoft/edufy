#!/usr/bin/env python3
import ast
import hashlib
import json
from pathlib import Path
import subprocess

ROOT = Path('/home/vostrikov/projects/edufy')
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT = PLAN / 'artifacts/A2/native-startup-authority-detail-correction-recheck'
REPORT = PLAN / 'execution/A2-native-startup-authority-detail-correction-recheck.md'
assert Path.cwd() == ROOT
sha = lambda path: hashlib.sha256(path.read_bytes()).hexdigest()
before = json.loads((OUT / 'read-only-before.json').read_text())
after = {path: sha(ROOT / path) for path in before}
assert after == before
(OUT / 'read-only-after.json').write_text(json.dumps(after, indent=2, sort_keys=True) + '\n')
cleanup_paths = ['storage/hybrid/native-detail-peer-47d821', 'storage/hybrid/native-detail-moby-peer-47d821']
assert all(not (ROOT / p).exists() and not (ROOT / p).is_symlink() for p in cleanup_paths)
checks = []
owned = [REPORT, *sorted(OUT.iterdir())]
for path in owned:
    if path.suffix == '.py':
        ast.parse(path.read_text())
    if path.name.endswith('.source'):
        continue  # Immutable upstream bytes and literal fixtures, not edited product.
    if path.suffix in ['.json', '.md', '.py']:
        argv = ['git', 'diff', '--no-index', '--check', '/dev/null', str(path)]
        p = subprocess.run(argv, cwd=ROOT, text=True, capture_output=True)
        checks.append({'argv': argv, 'exit': p.returncode, 'stdout': p.stdout, 'stderr': p.stderr})
        # --no-index returns1 for differing files even when --check is clean.
        assert p.returncode in [0, 1] and not p.stdout and not p.stderr, (path, p.stdout, p.stderr)
(OUT / 'final-checks.json').write_text(json.dumps({'syntax': 'PASS', 'whitespace': checks,
       'readonly_hashes_unchanged': len(after), 'cleanup_paths_absent': cleanup_paths}, indent=2, sort_keys=True) + '\n')
core = json.loads((OUT / 'commands.json').read_text())
matcher = json.loads((OUT / 'moby-matcher-commands.json').read_text())
results = json.loads((OUT / 'moby-matcher-results.json').read_text())
assert len(results['observed']) == 37
assert len(core) == 59 and all(c['exit'] == c['expected_exit'] for c in core)
assert len(matcher) == 2 and all(c['exit'] == 0 for c in matcher)
evidence = {str(path.relative_to(ROOT)): sha(path) for path in [REPORT, *sorted(OUT.iterdir())]
            if path.is_file() and path.name != 'terminal-result.json'}
terminal = {
    'schema_version': 1,
    'status': 'NEEDS_REPAIR_REMAINING_LA2_D1_EXACT_DOCKER_WHITELIST',
    'remaining_findings': [{'id': 'LA2-D1', 'requirement': 'exact Docker context whitelist',
        'reproduced': 'Actual pinned Moby APIs admit nine unknown inputs descendants; type/hash inventory validator still correctly rejects contaminated contexts'}],
    'passed': ['LA2-D1 complete inventory/fresh/repeat/safe boundary/prebuild validator', 'LA2-D2 all eleven configure record retention'],
    'report': str(REPORT.relative_to(ROOT)), 'report_sha256': sha(REPORT),
    'author_report_sha256': 'fae8b424e0afd9933876e82a94b38b9f903e091e811f12cfa765d425c43970ef',
    'author_terminal_sha256': '44b81492de14b8c7497990cd95430b4be4f6312aa6645e7ff205d8f66c4f4cbb',
    'recipe_sha256': '96d3d2f91a6dea255be5c742100745a485abf2d6015e22d311c67fca65ff23c0',
    'helper_sha256': '5d86b2320ae1244d802496f45a9f2c7f68a880085f2b46575da9487b7a134cce',
    'preparer_sha256': 'efdf20e014a3c48aa7af511cf3685e31af36f12b2fc598ccb30e6d000394c182',
    'core_check_groups': 31, 'core_subprocesses': 59,
    'core_expected_exit0': 33, 'core_expected_rejection_exit2': 26,
    'matcher_final_subprocesses': 2, 'matcher_case_count': 37, 'matcher_APIs': ['MatchesOrParentMatches', 'MatchesUsingParentResults'],
    'actual_moby_revision': '347bb8d8d557f90d1b75cd8bca3c0177f380a979',
    'moby_source_sha256': 'fc1b0f72111b7cd4eb32ebc0c8b5a1433fb6178eb0564b62280f1054af785222',
    'owned_fix_fixture_result': 'Both APIs admit all24 files+2dirs and reject all11 extras; directory-only fix still admits two file descendants',
    'commands': [
      {'argv': ['python3', '-B', str((OUT / 'check-recheck.py').relative_to(ROOT))], 'exit': 0},
      {'argv': ['python3', '-B', str((OUT / 'check-moby-whitelist.py').relative_to(ROOT))], 'exit': 0},
      {'argv': ['python3', '-B', str((OUT / 'finalize-recheck.py').relative_to(ROOT))], 'exit': 0}],
    'corrected_peer_harness_failure': 'Initial imported CONTEXT default was not relocated; exit1 retained separately; preparer unchanged',
    'research': {'authority': 'Root explicitly expanded to official-source read-only HTTP and pure pinned Go matcher experiment',
                 'failed_first_raw_fetch': 'HTTP404 for annotated tag-object SHA, before resolving commit',
                 'signer_verification': False, 'docker_engine_execution': False},
    'native_build_lease': 'HELD', 'native_authority': 'pending', 'accepted_owner_boots': 0,
    'future_build_dependencies': ['actual signed Debian indexes and package filename/name/version/arch/SHA lock', 'validated offline acquisition cache reuse or explicit hash-bound acquisition OCI frontend'],
    'readonly_unchanged': len(after), 'own_exact_scratch_removed': cleanup_paths,
    'safety': {'production_edits': False, 'author_edits': False, 'Docker_calls': 0, 'native_builds': 0,
               'product_PHP_executions': 0, 'primary_executions': 0, 'owner_mounts': 0, 'database_calls': 0,
               'global_state_mutation': False, 'commits': 0, 'pushes': 0},
    'evidence': evidence,
}
(OUT / 'terminal-result.json').write_text(json.dumps(terminal, indent=2, sort_keys=True) + '\n')
print(json.dumps({'status': terminal['status'], 'report_sha256': sha(REPORT),
                  'terminal_sha256': sha(OUT / 'terminal-result.json'), 'evidence_count': len(evidence),
                  'readonly_unchanged': len(after), 'own_scratch_removed': True}, sort_keys=True))

#!/usr/bin/env python3
"""Seal this peer's own outputs after verifying every protected byte again."""
import hashlib
import json
from pathlib import Path

ROOT = Path('/home/vostrikov/projects/edufy')
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT = PLAN / 'artifacts/A2/native-build-controls-correction-recheck'
SCRATCH = ROOT / 'storage/hybrid/native-controls-correction-recheck-fab37d'
REPORT = PLAN / 'execution/A2-native-build-controls-correction-recheck.md'

def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()

def save(path, obj):
    assert path.is_relative_to(OUT)
    path.write_text(json.dumps(obj, indent=2, sort_keys=True) + '\n')

delta = json.loads((OUT / 'authorized-root-aggregate-delta.json').read_text())
assert delta['root_commit'] == '1fbe1d8d9cc369092e07cf95a04a66ab9daa5cfa'
changes = {entry['path']: entry for entry in delta['exact_hash_transitions']}
assert set(changes) == {str((PLAN / name).relative_to(ROOT)) for name in ['handoff.md', 'status.json']}
for name in ['before-protected.json', 'supplement-before-protected.json']:
    protected = json.loads((OUT / name).read_text())
    for relative, expected in protected.items():
        actual = sha(ROOT / relative)
        if actual != expected:
            assert name == 'before-protected.json' and relative in changes, relative
            assert expected == changes[relative]['before'] and actual == changes[relative]['current'], relative
scratch = {}
for path in sorted(SCRATCH.rglob('*')):
    assert not path.is_symlink()
    scratch[str(path.relative_to(ROOT))] = {'type': 'directory' if path.is_dir() else 'regular_file',
                                         'sha256': None if path.is_dir() else sha(path)}
save(OUT / 'retained-reviewer-scratch.json', scratch)
primary = json.loads((OUT / 'results.json').read_text())
supplement = json.loads((OUT / 'supplement-results.json').read_text())
index = {str(path.relative_to(OUT)): sha(path) for path in sorted(OUT.rglob('*'))
         if path.is_file() and path.name not in ['evidence-index.json', 'terminal-result.json']}
save(OUT / 'evidence-index.json', index)
save(OUT / 'terminal-result.json', {
    'status': 'CONTROLS_PASS_BOUNDED', 'checks_exit': 0,
    'report_sha256': sha(REPORT), 'evidence_index_sha256': sha(OUT / 'evidence-index.json'),
    'evidence_file_count': len(index), 'frozen_sources': primary['source_sha256'],
    'primary_outcomes': len(primary['controls']), 'supplemental_outcomes': len(supplement['controls']),
    'actual_host_commands': len(primary['host_commands']), 'all_host_command_exits': 0,
    'author682_unchanged': True, 'old224_unchanged': True, 'initial15_unchanged': True,
    'retained_initial_seal_exit': 1, 'authorized_root_aggregate_update_commit': delta['root_commit'],
    'native_compile_performed': False, 'offline_experiment_performed': False,
    'reviewer_docker_network_php_db_execution': False, 'conditional_positive_fixtures_are_actual_proof': False,
    'native_implementation_finished': False, 'native_startup_source_owner_boot_fullA2_accepted': False,
    'remaining_dependencies': ['actual acquisition-only offline experiment and consumed proof; justified frontend only on proved miss',
                               'gated native compile/export', '11-module source/config/generated/output joins',
                               'ELF/distro/config/features closure', 'complete final build record/schema',
                               'fresh native byte repeat', 'independent final implementation review'],
    'reviewer_scratch_retained': str(SCRATCH.relative_to(ROOT)), 'native_resources_created': 0,
})
print(json.dumps({'report_sha256': sha(REPORT), 'terminal_sha256': sha(OUT / 'terminal-result.json'),
                  'index_sha256': sha(OUT / 'evidence-index.json'), 'evidence_file_count': len(index)}, sort_keys=True))

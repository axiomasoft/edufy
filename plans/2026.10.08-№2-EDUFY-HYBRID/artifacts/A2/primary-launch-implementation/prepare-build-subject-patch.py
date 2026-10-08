#!/usr/bin/env python3
"""Emit a reviewable common patch; do not modify artifacts.py."""
import difflib
from pathlib import Path
ROOT = Path('/home/vostrikov/projects/edufy')
ARTIFACTS = ROOT / 'scripts/hybrid/artifacts.py'
OUT = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/primary-launch-implementation/artifacts.py.proposed.patch'
old = ARTIFACTS.read_text()
start = old.index('def verify(output, composer=None, php=None, *, _candidate=False, _closure=False):')
boundary = old.index('    if not _candidate or _closure:\n', start)
end = old.index('\n\ndef promote(', boundary)
integrity = old[start:boundary].replace('def verify(output, composer=None, php=None, *, _candidate=False, _closure=False):',
                                      'def _verify_build_integrity(output, composer=None, php=None, *, _candidate=False):', 1)
integrity += '    return receipt, inventory, composition, spec, packages, inspection\n'
verify = '''\n\ndef verify(output, composer=None, php=None, *, _candidate=False, _closure=False):
    receipt, inventory, composition, spec, packages, inspection = _verify_build_integrity(
        output, composer, php, _candidate=_candidate)
'''
verify += old[boundary:end]
builder = '''

# No source-closure invocation enters this private build-subject factory.
_BUILD_SUBJECT_EPOCH = object()
_BUILD_SUBJECTS = {}


def verified_build_subject(root, *, php='target'):
    from types import MappingProxyType
    root = local(root)
    schema = read_json(root / 'artifact.json').get('schema_version')
    require(type(schema) is int and schema in {0, 1}, 'Build subject schema')
    receipt, inventory, composition, spec, packages, inspection = _verify_build_integrity(
        root, None, php, _candidate=schema == 0)
    rev = revision(receipt['revision'])
    manifests = {name: document(rev, name) for name in INPUT_MANIFESTS}
    require(set(receipt['input_manifest_sha256']) == set(INPUT_MANIFESTS), 'Build input manifest keys')
    for name, value in manifests.items():
        require(receipt['input_manifest_sha256'][name] == digest(canonical(build_projection(name, value))),
                'Committed build input manifest differs: ' + name)
    expected = manifests['artifacts']['profiles'][receipt['runtime']]
    require(build_projection('source', spec) == build_projection('source', expected), 'Committed source manifest differs')
    require(composition == selected_composition(manifests['composition'], receipt['runtime']), 'Committed process composition differs')
    contracts = {'schema_version': 1, 'contracts': [c for c in contracts_entries(manifests['contracts'])
        if receipt['runtime'] in c['consumers']]}
    require(read_json(root / 'runtime/contracts.json') == contracts, 'Committed contract provenance differs')
    require(receipt['root_lock_sha256'] == digest(committed(rev, 'composer.lock')), 'Committed root lock differs')
    for source in expected['source_files']:
        require(digest(committed(rev, source['path'])) == source['sha256']
            and inventory[source['path']] == source['sha256'], 'Committed source bytes differ: ' + source['path'])
    for name, package in packages.items():
        require({key: package[key] for key in ['record_sha256', 'tree_sha256']} ==
            manifests['artifacts']['package_inputs']['packages'][name], 'Committed package provenance differs: ' + name)
    data = canonical({'revision': rev, 'runtime': receipt['runtime'], 'source_manifest_sha256': receipt['source_sha256'],
        'root_lock_sha256': receipt['root_lock_sha256'], 'projected_lock_sha256': receipt['projected_lock_sha256'],
        'packages_sha256': receipt['packages_sha256'], 'autoload_sha256': receipt['autoload_sha256'],
        'process_composition_sha256': receipt['process_composition_sha256'],
        'classmap_sha256': digest(canonical(inspection['classmap'])), 'inventory_sha256': digest(canonical(inventory)),
        'artifact_sha256': digest((root / 'artifact.json').read_bytes())})
    # Only immutable bytes are exposed; staged files can change and must be replayed.
    subject = MappingProxyType({'root': root, 'data': data, 'classmap': canonical(inspection['classmap']),
        'inventory': canonical(inventory), 'epoch': _BUILD_SUBJECT_EPOCH})
    _BUILD_SUBJECTS[id(subject)] = subject
    return subject


def assert_current_build_subject(subject, *, php='target'):
    require(_BUILD_SUBJECTS.get(id(subject)) is subject and subject['epoch'] is _BUILD_SUBJECT_EPOCH,
            'Foreign or stale build subject')
    current = verified_build_subject(subject['root'], php=php)
    require(current['data'] == subject['data'] and current['classmap'] == subject['classmap']
        and current['inventory'] == subject['inventory'], 'Current build subject differs')
    return current
'''
new = old[:start] + integrity + verify + builder + old[end:]
compile(new, str(ARTIFACTS), 'exec')
OUT.write_text(''.join(difflib.unified_diff(old.splitlines(True), new.splitlines(True),
                                         fromfile='a/scripts/hybrid/artifacts.py', tofile='b/scripts/hybrid/artifacts.py')))
print(str(OUT.relative_to(ROOT)))

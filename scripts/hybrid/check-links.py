#!/usr/bin/env python3
"""Offline integrity and regression checks for the A1 link inventory."""
import hashlib
import importlib.util
import json
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
packages = {p['id']: p for p in json.loads((ROOT / 'architecture/manifests/packages.json').read_text())['packages']}

def require_package_profile_consistency(row):
    """Check the manifest independently of the generator's package decision."""
    if not row['owner_module'].startswith('package:') or row['consumer_module'] == row['owner_module']:
        return
    allowed = set(packages[row['owner_module'].removeprefix('package:')]['consumer_profiles'])
    consumer = row['consumer_module']
    requested = set(packages[consumer.removeprefix('package:')]['consumer_profiles']) if consumer.startswith('package:') else {row['consumer_service']} if row['consumer_service'] != 'composition' else set()
    permitted = bool(requested) and requested.issubset(allowed)
    if row['target']['kind'] == 'local':
        assert permitted, ('package outside consumer profile marked local', row['id'])
    assert row['target']['local_import_permitted'] is permitted, row['id']

count = 0
checks = []
for relative, key in [('architecture/ledger/code-links.json', 'links'), ('architecture/manifests/registrations.json', 'registrations')]:
    document = json.loads((ROOT / relative).read_text())
    assert document['schema_version'] == 1
    ids = set()
    for row in document[key]:
        assert row['id'] not in ids, row['id']
        ids.add(row['id'])
        evidence = row['source']
        data = (ROOT / evidence['path']).read_bytes()
        assert hashlib.sha256(data).hexdigest() == evidence['sha256'], evidence
        assert 1 <= evidence['line'] <= len(data.splitlines()), evidence
        assert row['target']['kind'] in ['local', 'API', 'event', 'kernel', 'K1', 'K2']
        for field in ['consumer_module', 'owner_module', 'consumer_service', 'owner_service', 'current_mechanism', 'current_atomicity', 'owning_slice', 'verification', 'status', 'confidence']:
            assert row[field], (row['id'], field)
        if key == 'links':
            assert row['target']['port_candidate']['current_symbol'] == row['symbol']
            assert row['target']['version'] is not None
            assert row['execution_context'] in ['test_fixture', 'migration', 'composition', 'runtime_source']
            require_package_profile_consistency(row)
        count += 1
checks.extend(['unique IDs', 'source existence/hash/line', 'ownership and target fields', 'concrete port candidates', 'fixture/migration/runtime distinction'])
links = json.loads((ROOT / 'architecture/ledger/code-links.json').read_text())['links']
identity_chatom = [row for row in links if row['consumer_module'] == 'Identity' and row['symbol'] == 'Chatom\\Contracts\\Chatable']
assert len(identity_chatom) == 2
for row in identity_chatom:
    assert row['target']['kind'] == 'API' and row['owner_service'] == 'community'
    assert row['owning_slice']['consumer'] == 'B2' and row['owning_slice']['composition'] == 'A2'
    mutant = {**row, 'target': {**row['target'], 'kind': 'local'}}
    try:
        require_package_profile_consistency(mutant)
    except AssertionError:
        pass
    else:
        raise AssertionError('Negative regression accepted Identity -> Chatom as local')
checks.append('package/profile consistency and rejected Identity -> Chatom local mutation')
canonical = [row for row in links if row['symbol'] == 'Identity\\Contracts\\CanonicalAccountResolver']
def require_k1_method_consistency(row):
    if row['symbol'] == 'Identity\\Contracts\\CanonicalAccountResolver' and row['target']['kind'] == 'K1':
        assert row['member'] == 'assertWritable' and row['current_mechanism'] in ['typed_receiver_call', 'container_receiver_call', 'static_access'], ('whole canonical interface cannot receive K1', row['id'])
for row in canonical:
    require_k1_method_consistency(row)
history = [row for row in canonical if row['member'] == 'historyIds']
assert history and {21, 40, 80}.issubset({row['source']['line'] for row in history if row['source']['path'] == 'Modules/Journal/src/Infrastructure/ParentDigestEloquentReader.php'})
assert any(row['member'] == 'effectiveId' and row['source']['path'].endswith('RecordAuthorPayout.php') and row['target']['kind'] == 'API' for row in canonical)
mutant = {**history[0], 'target': {**history[0]['target'], 'kind': 'K1'}}
try:
    require_k1_method_consistency(mutant)
except AssertionError:
    pass
else:
    raise AssertionError('Negative regression accepted historyIds -> K1')
checks.append('method-scoped K1 and rejected historyIds -> K1 mutation')

spec = importlib.util.spec_from_file_location('hybrid_link_discovery', ROOT / 'scripts/hybrid/discover-links.py')
discovery = importlib.util.module_from_spec(spec)
spec.loader.exec_module(discovery)
witness_doc = json.loads((ROOT / discovery.ART / 'manual-witnesses.json').read_text())
witnesses = {(s['path'], s['line'], s['category']): w for w in witness_doc['witnesses'] for s in w.get('covered_dynamic_sites', [])}
actual_dynamic = json.loads((ROOT / 'architecture/ledger/code-links.json').read_text())['dynamic_candidates']
instantiations = [row for row in actual_dynamic if row['category'] == 'dynamic_new_expression' and row['source']['path'] == 'Modules/Platform/src/Application/Lifecycle/RunRetentionPurge.php']
assert {row['source']['line'] for row in instantiations} == {27, 35}
assert all(row['expression'] == 'new ( $policy -> model ( ) )' and row['witness'] for row in instantiations)
# Same reviewed file/hash, different site: a file-level witness must not cover it.
unknown = {**instantiations[0], 'source': {**instantiations[0]['source'], 'line': 999999}}
discovery.attribute_dynamic(unknown, witnesses)
assert discovery.strict_attribution_errors([], [unknown]) == [unknown['source']]
assert unknown['witness'] is None and unknown['status'] == 'open_manual_attribution'
checks.append('parenthesized lifecycle new sites and strict rejection of an unknown site in a witnessed file')
registrations = json.loads((ROOT / 'architecture/manifests/registrations.json').read_text())
for schema in registrations['event_schemas_without_executable_classes']:
    assert not any(key in schema['schema'] for key in ['class', 'handlers', 'emitters', 'subscribers'])
checks.append('event schema metadata excludes executable classes')
kernel = json.loads((ROOT / 'architecture/manifests/kernel.json').read_text())
assert kernel['wildcard_permissions'] == []
assert all(item['class'].startswith('Platform\\') for item in kernel['files'])
checks.append('closed kernel list')
modules = json.loads((ROOT / 'architecture/manifests/modules.json').read_text())['modules']
for module in modules:
    assert any(r['category'] == 'root_provider_registration' and module['name'] + '\\' in r['expression'] for r in registrations['registrations']), module['name']
checks.append('all 21 legacy module providers covered')
php = subprocess.run(['php', str(ROOT / 'scripts/hybrid/test-links-parser.php')], text=True, capture_output=True, check=True, cwd=ROOT)
parser = json.loads(php.stdout)
strict = subprocess.run([sys.executable, str(ROOT / 'scripts/hybrid/discover-links.py'), '--check', '--strict'], text=True, capture_output=True, cwd=ROOT)
assert strict.returncode == 0, strict.stderr
print(json.dumps({'status': 'PASS', 'source_backed_records': count, 'checks': checks, 'parser': parser, 'strict_discovery': json.loads(strict.stdout), 'scope': 'offline integrity, not A1 business acceptance or runtime trace'}, ensure_ascii=False))

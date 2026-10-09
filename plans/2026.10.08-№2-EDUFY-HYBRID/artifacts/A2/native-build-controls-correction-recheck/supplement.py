#!/usr/bin/env python3
"""Supplemental finite fixtures for unresolved rootfs and conditional gate routing."""
import copy
import importlib.util
import json
from pathlib import Path
from unittest.mock import patch

ROOT = Path('/home/vostrikov/projects/edufy')
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT = PLAN / 'artifacts/A2/native-build-controls-correction-recheck'
TMP = ROOT / 'storage/hybrid/native-controls-correction-recheck-fab37d'

def module(name, path):
    spec = importlib.util.spec_from_file_location(name, path)
    result = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(result)
    return result

r = module('independent_checks', OUT / 'recheck.py')
b = module('supplement_builder', ROOT / 'scripts/hybrid/build-native-authority.py')
protected, sources, before = r.authenticate()
initial = PLAN / 'artifacts/A2/native-build-initial-controls-review'
initial_index = json.loads((initial / 'evidence-index.json').read_text())
assert len(initial_index) == 15
for name, expected in initial_index.items():
    assert r.digest((initial / name).read_bytes()) == expected
    protected[initial / name] = expected
r.save('supplement-before-protected.json', {str(p.relative_to(ROOT)): v for p, v in protected.items()})
b.ART = OUT
b.init = lambda: None
b.owned = lambda p: p if p.is_relative_to(OUT) or p.is_relative_to(TMP) else (_ for _ in ()).throw(ValueError('write outside own lane'))
receipt = b.context()
original_scratch = b.SCRATCH
binding = b.oci(original_scratch / 'acquisition/oci')
projected = b.layer_inventory(original_scratch / 'acquisition/oci', binding['manifest'])
actual = b.root_inventory(original_scratch / 'acquisition/rootfs')
for name, mutate in [('extra-file', lambda v: v.__setitem__('metadata.json', {'type': 'regular_file', 'sha256': '0' * 64})),
                     ('missing-package', lambda v: v.pop(next(p for p in v if p.endswith('.deb')))),
                     ('changed-package', lambda v: v[next(p for p in v if p.endswith('.deb'))].__setitem__('sha256', '0' * 64)),
                     ('extra-exporter-name', lambda v: v.__setitem__('provenance-other.json', copy.deepcopy(v['provenance.json'])))]:
    altered = copy.deepcopy(actual); mutate(altered)
    with patch.object(b, 'oci', return_value=binding), patch.object(b, 'layer_inventory', return_value=projected), patch.object(b, 'root_inventory', return_value=altered):
        r.reject('exact-rootfs-' + name, lambda: b.verify_rootfs('acquisition', 'peer-rootfs-' + name), 'exported rootfs does not match')
# A genuine copied base config byte change must fail the real read/hash validator.
config = OUT / 'official-base/config.json'
original_config = config.read_bytes()
config.write_bytes(original_config + b'\n')
try:
    r.reject('real-owned-base-config-byte', lambda: b.verify_base('acquisition', binding, 'peer-config-byte'), 'hash mismatch')
finally:
    config.write_bytes(original_config)
# Do not merely mock native_gate: run its full original->builder->consumed->live-history
# sequencing with synthetic returned validations, making all fixtures explicit.
acquired = json.loads((OUT / 'independent-positive/verified-acquisition.json').read_text())
simulated = copy.deepcopy(acquired)
simulated['acquisition_exec_networks'] = {k: 2 for k in simulated['acquisition_exec_networks']}
metadata = b.parse_json(b.read(original_scratch / 'acquisition/metadata.json'))
history = b.parse_json((PLAN / 'artifacts/A2/native-build-controls-correction/commands/history-readback-2/stdout').read_bytes())
history['Context'] = str((TMP / 'build-context').relative_to(ROOT))
(TMP / 'offline-cache-probe').mkdir()
(TMP / 'offline-cache-probe/metadata.json').write_text(json.dumps(metadata))
order = []
def validate(label, evidence_label, context_receipt):
    assert context_receipt == receipt
    order.append('rederive-' + label)
    return acquired if label == 'acquisition' else simulated
def builder(label):
    order.append('verify-exact-builder')
    return {'synthetic_fixture': True, 'name': b.BUILDER}
def command(label, argv, **kw):
    if argv[:3] == ['docker', 'buildx', 'history']:
        order.append('verify-consumed-live-history')
        assert argv[-1] == metadata['buildx.build.ref'].split('/')[-1]
        return 0, json.dumps(history).encode()
    assert argv[:3] == ['docker', 'buildx', 'build']
    order.append('inert-native-command')
    assert '--network=none' in argv and argv[argv.index('--target') + 1] == 'cli-candidate'
    r.save('conditional-full-gate-command.json', {'argv': argv, 'executed': False, 'offline_proof_fixture': True})
    return 0, b''
with patch.object(b, 'SCRATCH', TMP), patch.object(b, 'context', return_value=receipt), patch.object(b, 'validate_acquisition', side_effect=validate), patch.object(b, 'verify_builder', side_effect=builder), patch.object(b, 'command', side_effect=command):
    assert b.build('peer-conditional-full-gate', 'cli-candidate', 'none') == 0
assert order == ['rederive-acquisition', 'verify-exact-builder', 'rederive-offline-cache-probe', 'verify-consumed-live-history', 'inert-native-command']
r.okay('conditional-full-native-gate-positive', {'order': order, 'actual_offline_proof': False, 'actual_compile': False})
# Caller-provided current context differs before any rootfs/command verification.
changed_receipt = dict(receipt, caller_acceptance=True)
with patch.object(b, 'verify_rootfs') as rootfs, patch.object(b, 'command') as sentinel:
    r.reject('caller-context-proof', lambda: b.validate_acquisition('acquisition', 'peer-context-proof', changed_receipt), 'context differs')
    rootfs.assert_not_called(); sentinel.assert_not_called()
for path, expected in protected.items():
    assert r.digest(path.read_bytes()) == expected, str(path)
r.save('supplement-after-protected.json', {str(p.relative_to(ROOT)): v for p, v in protected.items()})
r.save('supplement-results.json', {'controls': r.RESULTS, 'initial15_unchanged': True, 'author682_unchanged': True, 'old224_unchanged': True,
                                   'new_host_docker_network_native_php_db_commands': 0, 'full_gate_positive_is_synthetic_fixture': True})
print(f'PASS: {len(r.RESULTS)} supplemental outcomes; original15/author682/old224 unchanged; no native execution.')

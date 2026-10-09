#!/usr/bin/env python3
"""Failure order of unchanged verify/promotion tails only; no acceptance proof."""
import importlib.util
from pathlib import Path
import shutil
import sys
from unittest.mock import patch
sys.dont_write_bytecode = True
ROOT = Path('/home/vostrikov/projects/edufy')
OUT = Path(__file__).resolve().parent
OWN = ROOT / 'storage/hybrid/helper-postapply-checks'
assert not OWN.exists()
OWN.mkdir(parents=True)
s = importlib.util.spec_from_file_location('artifacts', ROOT / 'scripts/hybrid/artifacts.py')
a = importlib.util.module_from_spec(s); s.loader.exec_module(a)
expected = '50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431'
assert a.digest(Path(a.__file__).read_bytes()) == expected
receipt = {'source_sha256': expected, 'kind': 'isolated unchanged-tail failure-order probes only',
           'actual_target_calls': 0, 'accepted_artifact': False, 'boot': False, 'cases': []}
def reject(name, fn, expected_message, exc=ValueError):
    try: fn()
    except exc as error:
        assert expected_message in str(error), str(error)
        receipt['cases'].append({'name': name, 'passed': True, 'reason': str(error)})
        print('PASS', name)
        return
    raise AssertionError('Unexpected acceptance: ' + name)
try:
    # Real inert JSON/file writes only in this lease; verify is stubbed solely
    # to reach the unchanged proof-input rejection/atomic publish failure order.
    artifact = OWN / 'promotion'; artifact.mkdir()
    proof = OWN / 'proof.json'; a.write_json(proof, {})
    coverage = OWN / 'coverage.json'; a.write_json(coverage, {})
    inputs = OWN / 'inputs.json'
    edge = {'id': 'inert', 'load_stage': 'inert_body'}
    def reset():
        shutil.rmtree(artifact); artifact.mkdir()
        a.write_json(artifact / 'artifact.json', {'schema_version': 0, 'source_gate_state': 'quarantined'})
        a.write_json(artifact / 'runtime/source.json', {'source_edges': [dict(edge)]})
    def fake_verify(*args, **kwargs): return {'status': 'isolated'}
    def attempt(name, pointers, error, *, verify=fake_verify):
        reset(); a.write_json(inputs, pointers)
        with patch.object(a, 'verify', verify):
            reject(name, lambda: a.promote(artifact, coverage, inputs), error)
        r = a.read_json(artifact / 'artifact.json')
        assert r['schema_version'] == 0 and r['source_gate_state'] == 'quarantined'
        assert not (artifact / '.promotion-receipt').exists()
    attempt('promotion exact inert proof input set', {}, 'Exact inert proof inputs required')
    pointer = {'path': str(proof), 'sha256': a.digest(proof.read_bytes())}
    attempt('promotion exact immutable pointer keys', {'inert': dict(pointer, extra='forged')}, 'Exact immutable proof input required')
    attempt('promotion pinned proof hash before JSON copy', {'inert': dict(pointer, sha256='0' * 64)}, 'Pinned promotion proof hash differs')
    proof.write_text('{')
    attempt('promotion malformed proof JSON before JSON copy', {'inert': {'path': str(proof), 'sha256': a.digest(proof.read_bytes())}}, 'Expecting property name')
    a.write_json(proof, {}); pointer['sha256'] = a.digest(proof.read_bytes())
    order = []
    def fail_closure(*args, **kwargs):
        order.append(dict(kwargs))
        if kwargs.get('_closure'): raise ValueError('isolated closure failure')
        return {'status': 'isolated'}
    attempt('promotion closure failure cannot publish schema1', {'inert': pointer}, 'isolated closure failure', verify=fail_closure)
    assert order == [{'_candidate': True}, {'_candidate': True, '_closure': True}]
    reset(); a.write_json(inputs, {'inert': pointer})
    def replace_failure(*args): raise OSError('isolated atomic replace failure')
    with patch.object(a, 'verify', fake_verify), patch.object(a.os, 'replace', replace_failure):
        reject('promotion atomic replacement failure leaves main schema0', lambda: a.promote(artifact, coverage, inputs), 'isolated atomic replace failure', OSError)
    assert a.read_json(artifact / 'artifact.json')['schema_version'] == 0
    assert a.read_json(artifact / '.promotion-receipt')['schema_version'] == 1
    reject('failed replacement temporary file cannot make main accepted', lambda: a.verify(artifact), 'Quarantined candidate')

    tail = OWN / 'verify-tail'; tail.mkdir()
    a.write_json(tail / 'artifact.json', {})
    a.write_json(tail / 'coverage.json', {})
    ih = a.digest((tail / 'coverage.json').read_bytes())
    inv = {'coverage.json': ih, 'input.php': 'abc'}
    spec = {'source_edges': [], 'source_edges_coverage': None}
    order = []
    def integrity(*args, **kwargs): return {'runtime': 'owner'}, inv, {'records': {}}, spec, {}, {'classmap': {}}
    class Gate:
        def verify_staged_gate(self, *args, **kwargs): order.append('gate')
    with patch.object(a, '_verify_build_integrity', integrity), patch.object(a, 'source_coverage_api', lambda: Gate()):
        reject('verify missing coverage pointer rejects before typed gate', lambda: a.verify(tail), 'exact source coverage pointer')
        assert not order
        spec['source_edges_coverage'] = {'path': 'coverage.json', 'sha256': '0' * 64}
        reject('verify drifted coverage bytes reject before typed gate', lambda: a.verify(tail), 'Staged source coverage missing/different')
        assert not order
        spec['source_edges_coverage']['sha256'] = ih
        e = {'id': 'same', 'source': {'path': 'input.php', 'sha256': 'abc'}, 'load_stage': 'inert_body'}
        spec['source_edges'] = [dict(e), dict(e)]
        reject('verify duplicate edges reject before typed gate', lambda: a.verify(tail), 'Duplicate staged source edge ID')
        assert not order
        spec['source_edges'] = [e]
        reject('verify inert missing admission fields after typed gate', lambda: a.verify(tail), 'Unproven inert body admission')
        assert order == ['gate']
        e.update(seam_id='s', operation_id='o', admission_record_ids=['absent'], proof={'path': 'proof.json', 'sha256': '0' * 64})
        reject('verify inert missing admission record after typed gate', lambda: a.verify(tail), 'Missing inert admission record')
        e['admission_record_ids'] = []
        # Empty admission IDs must still reject the required-field check.
        reject('verify inert empty admission record list remains refused', lambda: a.verify(tail), 'Unproven inert body admission')
finally:
    assert a.digest(Path(a.__file__).read_bytes()) == expected
    shutil.rmtree(OWN)
    receipt['cleanup'] = {'owned_scratch_absent': not OWN.exists(), 'source_after_sha256': expected}
    a.write_json(OUT / 'tail-receipt.json', receipt)
receipt['status'] = 'PASS'
a.write_json(OUT / 'tail-receipt.json', receipt)
print('PASS', len(receipt['cases']), 'isolated failure-order checks; no target call')

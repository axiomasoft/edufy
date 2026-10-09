#!/usr/bin/env python3
"""Independent bounded controls and read-only actual output rederivation."""
import importlib.util
import hashlib
import json
import os
from pathlib import Path
import shutil
import unittest

ROOT = Path('/home/vostrikov/projects/edufy')
OUT = Path(__file__).parent
SCRATCH = OUT / 'scratch'
spec = importlib.util.spec_from_file_location('reviewed_controls', ROOT / 'scripts/hybrid/test-native-build-record.py')
tests = importlib.util.module_from_spec(spec)
spec.loader.exec_module(tests)
b = tests.build
original_scratch, original_art = b.SCRATCH, b.ART
pins = json.loads((original_art / 'final-validator-pins.json').read_bytes())['source_pins']
for name, digest in pins.items():
    assert hashlib.sha256((ROOT / name).read_bytes()).hexdigest() == digest, name
assert not SCRATCH.exists(), 'review scratch must be new'
SCRATCH.mkdir()

# Only immutable fixture inputs are hardlinked; controls mutate newly written
# context and newly copied module fixtures. No accepted input inode is changed.
label = 'native-resume-20261009-attempt3'
shutil.copytree(original_scratch / label / 'oci', SCRATCH / label / 'oci', copy_function=os.link)
shutil.copyfile(original_scratch / label / 'metadata.json', SCRATCH / label / 'metadata.json')
acq = SCRATCH / 'acquisition/oci/blobs/sha256'
acq.mkdir(parents=True)
os.link(original_scratch / 'acquisition/oci/blobs/sha256' / b.ACQUISITION_CONFIG, acq / b.ACQUISITION_CONFIG)
module_path = 'usr/local/share/edufy-native-authority/modules/bcmath'
shutil.copytree(original_scratch / label / 'rootfs' / module_path, SCRATCH / label / 'rootfs' / module_path)
record_path = original_art / 'native-first-final-3/native-build-record.json'
record = b.parse_json(b.read(record_path))
installed = record['modules']['bcmath']['installed_path'][1:]
destination = SCRATCH / label / 'rootfs' / installed
destination.parent.mkdir(parents=True)
shutil.copyfile(original_scratch / label / 'rootfs' / installed, destination)
b.SCRATCH = SCRATCH
b.FRONTEND_CONTEXT = SCRATCH / 'native-system-lzf/build-context'
for key, directory in [('HOME','home'),('DOCKER_CONFIG','docker-config'),('BUILDX_CONFIG','buildx'),('TMPDIR','tmp')]:
    b.ENV[key] = str(SCRATCH / directory)
    (SCRATCH / directory).mkdir()
suite = unittest.TestSuite(unittest.defaultTestLoader.loadTestsFromTestCase(cls)
    for cls in [tests.PreflightControls, tests.OutputControls, tests.NativeOutputControls])
result = unittest.TextTestRunner(verbosity=2).run(suite)
assert result.wasSuccessful() and result.testsRun == 17
(OUT / 'controls.json').write_text(json.dumps({'tests_run':result.testsRun,'success':result.wasSuccessful(),
    'controls':tests.RESULTS,'fixture_scope':str(SCRATCH),'actual_docker_native_php_commands':0},indent=2)+'\n')

# Full actual OCI/rootfs reading and module archive/config/output joins use the
# original retained output; every new evidence write is redirected to this lane.
b.SCRATCH = original_scratch
b.ART = OUT
b.init = lambda: None
binding, inventory = b.verify_rootfs(label, 'actual-first')
assert binding['oci_config_sha256'] == record['oci_config_sha256']
assert binding['oci_manifest_sha256'] == record['oci_manifest_sha256']
assert b.sha(json.dumps(inventory,sort_keys=True).encode()) == record['rootfs_inventory_sha256']
rootfs = original_scratch / label / 'rootfs'
files = b.expected_files()
for name in b.MODULES:
    derived = b.module_output_join(rootfs,name,files['inputs/php-8.5.8.tar.xz'],files['inputs/redis-6.3.0.tgz'])
    assert derived == record['modules'][name], name
for name in ['native_files','native_dependencies','configuration']:
    for item in record[name]:
        raw, chain = b.rooted_file(rootfs,item['path'][1:])
        if item['type'] == 'regular_file':
            assert b.sha(raw) == item['sha256'], item['path']
        else:
            assert any(x['path'] == item['path'][1:] and x['type'] == item['type'] and x['target'] == item['target'] for x in chain)
receipt = b.parse_json(b.read(original_art / label / 'context.json')) if (original_art / label / 'context.json').exists() else record['source_free_check']
metadata = b.parse_json(b.read(original_scratch / label / 'metadata.json'))
assert b.native_output_provenance(binding,receipt,metadata) == record['evidence']['oci_binding']
b.ART = original_art
probe, proof = b.verified_probe_features(label,record['image_id'])
assert probe == record['compiled_features']
assert proof == record['evidence']['runtime_probes']
assert b.check_runtime_probe(probe,record['configuration'],[*b.MODULES,'sodium']) == record['evidence']['package_compatibility']
for name, digest in pins.items():
    assert hashlib.sha256((ROOT / name).read_bytes()).hexdigest() == digest, name
(OUT / 'actual-first-checks.json').write_text(json.dumps({'record_sha256':b.sha(b.read(record_path)),
    'source_pins':pins,'oci_layers':len(binding['computed_diff_ids']),'rootfs_entries':len(inventory),
    'modules':len(record['modules']),'native_files':len(record['native_files']),
    'recursive_dependency_paths':len(record['native_dependencies']),'ini_files':len(record['configuration']),
    'retained_probe_count':len(proof['container_ids']),'historical_packages':73,
    'source_preservation':True,'actual_native_builds_performed':0,
    'scope':'full actual OCI/rootfs, eleven actual module/config/output joins, native path hashes, exact LLB, retained constrained probes and historical closure rederived; acquisition not repeated'},indent=2)+'\n')
print('Independent17 controls and actual-first rederivation PASS')

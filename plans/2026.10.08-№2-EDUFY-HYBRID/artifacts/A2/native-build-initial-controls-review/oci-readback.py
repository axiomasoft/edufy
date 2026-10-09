#!/usr/bin/env python3
"""Read retained acquisition OCI/rootfs bytes; never launch any container."""
import gzip
import importlib.util
import json
from pathlib import Path
ROOT = Path('/home/vostrikov/projects/edufy')
OUT = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-build-initial-controls-review'
spec = importlib.util.spec_from_file_location('peer_oci', ROOT / 'scripts/hybrid/build-native-authority.py')
b = importlib.util.module_from_spec(spec)
spec.loader.exec_module(b)
scratch = ROOT / 'storage/hybrid/native-sourcefree-build-20261009-6b4a7d/acquisition'
layout = scratch / 'oci'
binding = b.oci(layout)
projected = b.layer_inventory(layout, binding['manifest'])
actual = b.root_inventory(scratch / 'rootfs')
extra, missing = sorted(set(actual) - set(projected)), sorted(set(projected) - set(actual))
different = sorted(p for p in set(actual) & set(projected) if actual[p] != projected[p])
assert extra == ['provenance.json'] and not missing and not different
diff_ids = []
for layer in binding['manifest']['layers']:
    raw = b.blob(layout, layer)
    if raw[:2] == b'\x1f\x8b': raw = gzip.decompress(raw)
    diff_ids.append('sha256:' + b.sha(raw))
assert diff_ids == binding['config']['rootfs']['diff_ids']
local = json.loads(b.read(scratch / 'rootfs/provenance.json'))
subjects = {item['name'].removeprefix('./'): item['digest']['sha256'] for item in local['subject']}
regular = {p: item['sha256'] for p, item in projected.items() if item['type'] == 'regular_file'}
assert len(subjects) == len(local['subject']) == len(regular) == 9192
assert subjects == regular
index = json.loads(b.read(layout / 'index.json'))
descs = index['manifests']
while len(descs) == 1 and 'index' in descs[0]['mediaType']:
    descs = json.loads(b.blob(layout, descs[0]))['manifests']
atts = [d for d in descs if d.get('annotations', {}).get('vnd.docker.reference.type') == 'attestation-manifest']
assert len(atts) == 1
att = atts[0]
assert att['annotations']['vnd.docker.reference.digest'] == 'sha256:' + binding['oci_manifest_sha256']
att_manifest = json.loads(b.blob(layout, att))
statements = [json.loads(b.blob(layout, layer)) for layer in att_manifest['layers']]
assert len(statements) == 1
oci_statement = statements[0]
assert oci_statement['_type'] == local['_type'] and oci_statement['predicateType'] == local['predicateType']
assert oci_statement['subject'] == []
def differences(a, z, path=''):
    if type(a) != type(z): return [path]
    if isinstance(a, dict):
        result = []
        for key in sorted(set(a) | set(z)):
            child = path + '/' + key
            result += [child] if key not in a or key not in z else differences(a[key], z[key], child)
        return result
    if isinstance(a, list):
        if len(a) != len(z): return [path]
        return [p for i, (x, y) in enumerate(zip(a, z)) for p in differences(x, y, path + '/' + str(i))]
    return [] if a == z else [path]
predicate_diffs = differences(local['predicate'], oci_statement['predicate'])
assert predicate_diffs == ['/runDetails/metadata/buildkit_metadata/layers/step8:0']
result = {'oci_manifest_sha256': binding['oci_manifest_sha256'], 'oci_config_sha256': binding['oci_config_sha256'], 'rootfs_extra': extra, 'rootfs_missing': missing, 'rootfs_different': different, 'computed_diff_ids': diff_ids, 'computed_diff_ids_match_config': True, 'regular_subject_count': len(regular), 'local_subjects_exactly_match_projected_regular_bytes': True, 'attestation_reference_matches_image': True, 'oci_statement_subject': [], 'local_and_oci_predicate_differences': predicate_diffs, 'local_provenance_sha256': b.sha(b.read(scratch / 'rootfs/provenance.json')), 'oci_statement_sha256': b.sha(b.blob(layout, att_manifest['layers'][0])), 'scope': 'read-only diagnostic evidence; frozen helper still must implement these checks and pinned base/keyring binding before compile'}
(OUT / 'oci-readback.json').write_text(json.dumps(result, indent=2, sort_keys=True) + '\n')
print('OCI blob checks, computed layer diff_ids, exact 9192 regular subjects, and sole predicate difference independently verified; current rootfs rejection preserved')

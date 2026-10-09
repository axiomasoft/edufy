#!/usr/bin/env python3
"""Scoped, source-free negative controls. No Docker, PHP, DB or owner tree."""
import importlib.util
import copy
import json
import os
from pathlib import Path
import shutil
import sys
import time
from unittest import mock
import unittest

spec = importlib.util.spec_from_file_location('native_builder', Path(__file__).with_name('build-native-authority.py'))
build = importlib.util.module_from_spec(spec)
spec.loader.exec_module(build)
RESULTS = []


def rejected(name, action):
    try:
        action()
    except (ValueError, OSError, KeyError) as error:
        RESULTS.append({'control': name, 'result': 'rejected', 'exception': type(error).__name__, 'reason': str(error)})
        return
    raise AssertionError(name + ': unexpectedly accepted')


class PreflightControls(unittest.TestCase):
    def test_exact_context_rejects_extra_corrupt_and_link(self):
        build.context(prepare=True)
        context = build.SCRATCH / 'build-context'
        extra = context / 'inputs/owner.php'
        extra.write_bytes(b'inert owner-source contamination fixture')
        try:
            with self.assertRaises(ValueError):
                build.context()
        finally:
            extra.unlink()
        recipe = context / 'Dockerfile'
        original = recipe.read_bytes()
        recipe.write_bytes(original + b'\n# changed\n')
        try:
            with self.assertRaises(ValueError):
                build.context()
        finally:
            recipe.write_bytes(original)
        recipe.unlink()
        recipe.symlink_to(build.RECIPE)
        try:
            with self.assertRaises(ValueError):
                build.context()
        finally:
            recipe.unlink()
            recipe.write_bytes(original)
        self.assertTrue(build.context()['source_free'])

    def test_no_caller_receipt_controls_expected_inputs(self):
        files = build.expected_files()
        self.assertEqual(24, len(files))
        self.assertEqual(build.PINS['build-extensions.sh'], build.sha(files['inputs/build-extensions.sh']))
        self.assertEqual(16, sum(name.startswith('inputs/conf.d/') for name in files))

    def test_write_scope_and_parent_link_rejected(self):
        with self.assertRaises(ValueError):
            build.owned(build.ROOT / 'scripts/hybrid/composition.py')
        link = build.SCRATCH / 'test-parent-link'
        link.symlink_to(build.SCRATCH, target_is_directory=True)
        try:
            with self.assertRaises(ValueError):
                build.owned(link / 'output')
        finally:
            link.unlink()

    def test_signed_index_duplicates_reject(self):
        record = b'Package: x\nVersion: 1\nArchitecture: amd64\nFilename: pool/x.deb\nSHA256: ' + b'0' * 64 + b'\n'
        with self.assertRaises(ValueError):
            build.package_entries(record + b'\n' + record)

    def test_oci_blob_substitution_rejected(self):
        layout = build.SCRATCH / 'test-oci'
        digest = build.sha(b'correct')
        path = layout / 'blobs/sha256' / digest
        build.write(path, b'substituted')
        with self.assertRaises(ValueError):
            build.blob(layout, {'digest': 'sha256:' + digest, 'size': 7})

    def test_schema_rejects_acceptance_flag_and_unknown_module(self):
        import jsonschema
        schema = json.loads(Path(__file__).with_name('native-build-record.schema.json').read_text())
        validator = jsonschema.Draft202012Validator(schema)
        errors = list(validator.iter_errors({'accepted': True, 'modules': {'unknown': {}}}))
        self.assertTrue(any(e.validator == 'additionalProperties' and list(e.path) == [] for e in errors))
        self.assertTrue(any(e.validator == 'additionalProperties' and list(e.path) == ['modules'] for e in errors))


class AcquisitionControls(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.fixtures = build.SCRATCH / ('correction-controls-' + str(time.time_ns()))
        build.owned(cls.fixtures).mkdir()
        cls.layout = build.SCRATCH / 'acquisition/oci'
        cls.binding = build.oci(cls.layout)
        cls.projected = build.layer_inventory(cls.layout, cls.binding['manifest'])
        cls.local_raw = build.read(build.SCRATCH / 'acquisition/rootfs/provenance.json')
        cls.local = build.parse_json(cls.local_raw)
        cls.lock_raw = build.read(build.ACQUISITION_ART / 'acquisition/debian-lock.json')
        cls.lock = build.parse_json(cls.lock_raw)

    def test_00_real_acquisition_layer_and_exporter_positive(self):
        self.assertEqual(18, len(self.binding['computed_diff_ids']))
        self.assertEqual(self.binding['computed_diff_ids'], self.binding['config']['rootfs']['diff_ids'])
        result = build.local_provenance(self.local_raw, self.projected, self.binding)
        self.assertEqual(9192, result['subject_count'])
        RESULTS.append({'control': 'genuine18layers9192subjects', 'result': 'verified'})

    def test_01_all_forged_lock_entry_gates_deny_before_command(self):
        fixture = self.fixtures / 'forged-artifacts'
        (fixture / 'acquisition').mkdir(parents=True)
        cases = {'one-property-lock': {'inrelease_sha256': build.INRELEASE},
                 'empty-packages': dict(self.lock, packages=[]),
                 'changed-oci-config': dict(self.lock, oci_config_sha256='0' * 64)}
        changed = copy.deepcopy(self.lock)
        changed['packages'][0]['sha256'] = '0' * 64
        cases['changed-deb-sha'] = changed
        for name, value in cases.items():
            raw = json.dumps(value).encode()
            path = fixture / 'acquisition/debian-lock.json'
            path.write_bytes(raw)
            build.write(build.ART / 'fixtures' / (name + '.json'), raw)
            with mock.patch.object(build, 'ACQUISITION_ART', fixture), mock.patch.object(build, 'command') as sentinel:
                rejected(name, lambda: build.build('control-' + name, 'cli-candidate', 'none'))
                sentinel.assert_not_called()
        path.unlink()
        path.symlink_to(build.ACQUISITION_ART / 'acquisition/debian-lock.json')
        with mock.patch.object(build, 'ACQUISITION_ART', fixture), mock.patch.object(build, 'command') as sentinel:
            rejected('linked-lock', lambda: build.build('control-linked-lock', 'cli-candidate', 'none'))
            sentinel.assert_not_called()

    def test_02_actual_returned_helper_payload_pin(self):
        module = build.preparer()
        fixture = self.fixtures / 'payload'
        fixture.mkdir()
        (fixture / 'Dockerfile.proposed').write_bytes(build.read(build.REVIEWED / 'Dockerfile.proposed'))
        (fixture / 'build-extensions.sh').write_bytes(build.read(build.REVIEWED / 'build-extensions.sh') + b'\n# inert substitution\n')
        module.OUT = fixture
        with mock.patch.object(build, 'preparer', return_value=module), mock.patch.object(build, 'command') as sentinel:
            rejected('actually-consumed-helper', lambda: build.build('control-helper', 'cli-candidate', 'none'))
            sentinel.assert_not_called()

    def test_03_provenance_protocol_subject_and_predicate_substitutions(self):
        cases = {}
        changed = copy.deepcopy(self.local)
        changed['subject'].append(copy.deepcopy(changed['subject'][0]))
        cases['duplicate-subject'] = changed
        changed = copy.deepcopy(self.local)
        changed['subject'][0]['digest']['sha256'] = '0' * 64
        cases['changed-subject-hash'] = changed
        changed = copy.deepcopy(self.local)
        changed['subject'][0]['name'] = '../outside'
        cases['traversal-subject'] = changed
        changed = copy.deepcopy(self.local)
        changed['subject'].pop()
        cases['missing-subject'] = changed
        changed = copy.deepcopy(self.local)
        changed['predicateType'] = 'unknown-protocol'
        cases['provenance-protocol'] = changed
        changed = copy.deepcopy(self.local)
        changed['predicate']['runDetails']['builder']['id'] = 'unknown-builder'
        cases['other-predicate-difference'] = changed
        for name, value in cases.items():
            raw = json.dumps(value).encode()
            build.write(build.ART / 'fixtures' / (name + '.json'), raw)
            rejected(name, lambda raw=raw: build.local_provenance(raw, self.projected, self.binding))
        changed_binding = copy.deepcopy(self.binding)
        changed_binding['attestation']['predicate']['runDetails']['metadata']['buildkit_metadata']['layers']['step8:0'][0].pop()
        rejected('non-derived-terminal-layers', lambda: build.local_provenance(self.local_raw, self.projected, changed_binding))

    def fixture_oci(self, name):
        fixture = self.fixtures / name
        shutil.copytree(self.layout, fixture)
        # Exported OCI blobs are read-only. Change mode only on independent
        # owned copies used for substitution controls, preserving originals.
        for path in fixture.rglob('*'):
            if path.is_file():
                path.chmod(0o600)
        return fixture

    def rewrite_descriptor(self, layout, original, obj):
        raw = json.dumps(obj, separators=(',', ':')).encode()
        desc = dict(original, digest='sha256:' + build.sha(raw), size=len(raw))
        build.write(layout / 'blobs/sha256' / desc['digest'][7:], raw)
        return desc

    def mutated_config_oci(self, name, mutate):
        fixture = self.fixture_oci(name)
        outer = build.parse_json(build.read(fixture / 'index.json'))
        platform = build.parse_json(build.blob(fixture, outer['manifests'][0]))
        image_desc = platform['manifests'][0]
        manifest = build.parse_json(build.blob(fixture, image_desc))
        config = build.parse_json(build.blob(fixture, manifest['config']))
        mutate(config)
        manifest['config'] = self.rewrite_descriptor(fixture, manifest['config'], config)
        platform['manifests'][0] = self.rewrite_descriptor(fixture, image_desc, manifest)
        # Rebind the reference too so rejection reaches actual diff_id validation.
        platform['manifests'][1]['annotations']['vnd.docker.reference.digest'] = platform['manifests'][0]['digest']
        outer['manifests'][0] = self.rewrite_descriptor(fixture, outer['manifests'][0], platform)
        build.write(fixture / 'index.json', json.dumps(outer))
        return fixture

    def test_04_layer_digest_and_rehashed_config_diffid_order_count(self):
        fixture = self.fixture_oci('changed-layer')
        descriptor = self.binding['manifest']['layers'][0]
        path = fixture / 'blobs/sha256' / descriptor['digest'][7:]
        build.write(path, build.read(path) + b'inert changed layer bytes')
        rejected('changed-layer-payload', lambda: build.oci(fixture))
        fixture = self.mutated_config_oci('rehashed-diffid', lambda c: c['rootfs']['diff_ids'].__setitem__(0, 'sha256:' + '0' * 64))
        rejected('rehashed-config-diffid', lambda: build.oci(fixture))
        fixture = self.mutated_config_oci('rehashed-diffid-order', lambda c: c['rootfs']['diff_ids'].reverse())
        rejected('rehashed-config-diffid-order', lambda: build.oci(fixture))
        fixture = self.mutated_config_oci('rehashed-diffid-count', lambda c: c['rootfs']['diff_ids'].pop())
        rejected('rehashed-config-diffid-count', lambda: build.oci(fixture))

    def test_05_oci_attestation_reference_and_wrapper_substitutions(self):
        fixture = self.fixture_oci('changed-reference')
        outer = build.parse_json(build.read(fixture / 'index.json'))
        platform = build.parse_json(build.blob(fixture, outer['manifests'][0]))
        platform['manifests'][1]['annotations']['vnd.docker.reference.digest'] = 'sha256:' + '0' * 64
        outer['manifests'][0] = self.rewrite_descriptor(fixture, outer['manifests'][0], platform)
        build.write(fixture / 'index.json', json.dumps(outer))
        rejected('attestation-image-reference', lambda: build.oci(fixture))
        outer['manifests'].append(copy.deepcopy(outer['manifests'][0]))
        build.write(fixture / 'index.json', json.dumps(outer))
        rejected('duplicate-oci-wrapper', lambda: build.oci(fixture))

    def test_06_base_prefix_config_and_keyring_substitutions(self):
        binding = copy.deepcopy(self.binding)
        binding['computed_diff_ids'][0] = 'sha256:' + '0' * 64
        rejected('base-computed-prefix', lambda: build.verify_base('acquisition', binding, 'control-base-prefix'))
        fake_art = self.fixtures / 'base-art'
        shutil.copytree(build.ART / 'official-base', fake_art / 'official-base')
        config = fake_art / 'official-base/config.json'
        config.write_bytes(config.read_bytes() + b' ')
        with mock.patch.object(build, 'ART', fake_art):
            rejected('official-base-config-bytes', lambda: build.verify_base('acquisition', self.binding, 'control-base-config'))
        label = str((self.fixtures / 'keyring').relative_to(build.SCRATCH))
        fixture = build.SCRATCH / label
        shutil.copytree(self.layout, fixture / 'oci')
        key = fixture / 'rootfs/usr/share/keyrings'
        key.mkdir(parents=True)
        original = build.SCRATCH / 'acquisition/rootfs/usr/share/keyrings'
        (key / 'debian-archive-keyring.gpg').symlink_to('debian-archive-keyring.pgp')
        (key / 'debian-archive-keyring.pgp').write_bytes(build.read(original / 'debian-archive-keyring.pgp'))
        retained = fixture / 'rootfs/usr/local/share/edufy-native-authority/debian-archive-keyring.gpg'
        retained.parent.mkdir(parents=True)
        retained.write_bytes(build.read(original / 'debian-archive-keyring.pgp') + b'inert substitution')
        rejected('retained-keyring-substitution', lambda: build.verify_base(label, self.binding, 'control-keyring'))
        retained.write_bytes(build.read(original / 'debian-archive-keyring.pgp'))
        (key / 'debian-archive-keyring.pgp').write_bytes(retained.read_bytes() + b'inert current substitution')
        rejected('current-keyring-substitution', lambda: build.verify_base(label, self.binding, 'control-current-keyring'))

    def test_07_signed_index_and_exact_package_substitutions(self):
        release = build.read(build.ACQUISITION_ART / 'acquisition/InRelease')
        index = build.read(build.ACQUISITION_ART / 'acquisition/Packages')
        rejected('signed-package-index-byte', lambda: build.verified_package_index(release, index + b'\n'))
        entries = build.verified_package_index(release, index)
        package = self.lock['packages'][0]
        fields = {'Package': package['name'], 'Version': package['version'], 'Architecture': package['architecture']}
        raw = build.read(build.SCRATCH / 'acquisition/rootfs/var/cache/apt/archives' / package['local_filename'])
        self.assertEqual(package, build.checked_package(raw, fields, entries, package['local_filename']))
        rejected('downloaded-deb-byte', lambda: build.checked_package(raw + b'x', fields, entries, package['local_filename']))
        for name, key, value in [('deb-name', 'Package', 'unlisted-package'), ('deb-version', 'Version', '999'), ('deb-architecture', 'Architecture', 'arm64')]:
            changed = dict(fields, **{key: value})
            rejected(name, lambda changed=changed: build.checked_package(raw, changed, entries, package['local_filename']))

    def test_08_no_extra_target_cache_or_network_bypass(self):
        for name, args in [('extra-target', {'extra': ['--target', 'native-build']}),
                           ('extra-cache', {'extra': ['--cache-from', 'type=registry,ref=unlisted']}),
                           ('all-no-cache', {'no_cache': True})]:
            with mock.patch.object(build, 'command') as sentinel:
                rejected(name, lambda args=args: build.build('control-' + name, 'cli-candidate', 'none', **args))
                sentinel.assert_not_called()
        with mock.patch.object(build, 'command') as sentinel:
            rejected('networked-native-target', lambda: build.build('control-network', 'cli-candidate', 'default'))
            sentinel.assert_not_called()

    def test_09_copied_networked_acquisition_cannot_be_cache_proof(self):
        consumed = {'wrapper_digest': self.binding['wrapper_digest'], 'acquisition_exec_networks': {'step7': 2, 'step8': 0}}
        metadata = build.parse_json(build.read(build.SCRATCH / 'acquisition/metadata.json'))
        with mock.patch.object(build, 'command') as sentinel:
            rejected('copied-networked-cache-proof', lambda: build.verify_consumed_cache(consumed, metadata, 'control-networked-cache'))
            sentinel.assert_not_called()
        consumed['acquisition_exec_networks']['step8'] = 2
        fake_history = {'Ref': metadata['buildx.build.ref'].split('/')[-1], 'Target': 'acquisition',
                        'Context': str((build.SCRATCH / 'build-context').relative_to(build.ROOT)),
                        'Dockerfile': 'Dockerfile', 'Platform': ['linux/amd64'], 'Status': 'completed', 'Config': {},
                        'Attachments': []}
        with mock.patch.object(build, 'command', return_value=(0, json.dumps(fake_history).encode())):
            rejected('unbound-live-cache-output', lambda: build.verify_consumed_cache(consumed, metadata, 'control-cache-output'))

    def test_10_real_signed_acquisition_cannot_compile_without_consumption(self):
        self.assertFalse((build.SCRATCH / 'offline-cache-probe').exists())
        command = build.command
        compile_calls = []
        def compile_sentinel(label, argv, **kwargs):
            if argv[:3] == ['docker', 'buildx', 'build']:
                compile_calls.append(argv)
                raise AssertionError('compile command reached')
            return command(label, argv, **kwargs)
        with mock.patch.object(build, 'command', side_effect=compile_sentinel):
            rejected('genuine-signed-acquisition-missing-consumption',
                     lambda: build.build('control-real-no-cache-proof-' + self.fixtures.name, 'cli-candidate', 'none'))
        self.assertEqual([], compile_calls)

    def test_11_selected_builder_endpoint_and_options_reject_before_contact(self):
        node = build.parse_json(build.read(Path(build.ENV['BUILDX_CONFIG']) / 'instances' / build.BUILDER))
        fixture = self.fixtures / 'builder-config'
        (fixture / 'instances').mkdir(parents=True)
        for name, key, value in [('builder-endpoint', 'Endpoint', 'tcp://unowned:1234'),
                                 ('builder-node', 'Name', 'unowned-node'),
                                 ('builder-platform', 'Platforms', [{'os': 'linux', 'architecture': 'arm64'}]),
                                 ('builder-options', 'DriverOpts', {'image': 'unlisted'})]:
            changed = copy.deepcopy(node)
            changed['Nodes'][0][key] = value
            (fixture / 'instances' / build.BUILDER).write_text(json.dumps(changed))
            build.write(build.ART / 'fixtures' / (name + '.json'), json.dumps(changed))
            with mock.patch.object(build, 'ENV', dict(build.ENV, BUILDX_CONFIG=str(fixture))), mock.patch.object(build, 'command') as sentinel:
                rejected(name, lambda: build.verify_builder('control-' + name))
                sentinel.assert_not_called()


if __name__ == '__main__':
    module = __import__(__name__)
    suite = (unittest.defaultTestLoader.loadTestsFromNames(sys.argv[1:], module) if len(sys.argv) > 1
             else unittest.defaultTestLoader.loadTestsFromModule(module))
    result = unittest.TextTestRunner(verbosity=2).run(suite)
    build.save(build.ART / ('focused-controls-' + str(time.time_ns()) + '.json'),
               {'controls': RESULTS, 'tests_run': result.testsRun, 'success': result.wasSuccessful(),
                'errors': len(result.errors), 'failures': len(result.failures),
                'native_builds_performed': 0, 'fixture_scope': str(build.SCRATCH)})
    raise SystemExit(0 if result.wasSuccessful() else 1)

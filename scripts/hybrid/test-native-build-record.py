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
        context = build.FRONTEND_CONTEXT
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
        self.assertEqual(build.NATIVE_HELPER_SHA, build.sha(files['inputs/build-extensions.sh']))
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
        missing_probe = self.fixtures / 'absent-import-proof'
        self.assertFalse(missing_probe.exists())
        command = build.command
        compile_calls = []
        def compile_sentinel(label, argv, **kwargs):
            if argv[:3] == ['docker', 'buildx', 'build']:
                compile_calls.append(argv)
                raise AssertionError('compile command reached')
            return command(label, argv, **kwargs)
        with mock.patch.object(build, 'command', side_effect=compile_sentinel), mock.patch.object(build, 'FRONTEND_PROBE', missing_probe):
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


class FrontendControls(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        build.context(prepare=True)
        cls.fixtures = build.SCRATCH / ('frontend-controls-' + str(time.time_ns()))
        build.owned(cls.fixtures).mkdir()
        cls.binding = build.oci(build.FRONTEND_PROBE / 'oci')
        cls.projected = build.layer_inventory(build.FRONTEND_PROBE / 'oci', cls.binding['manifest'])
        cls.local_raw = build.read(build.FRONTEND_PROBE / 'rootfs/provenance.json')
        cls.consumed = build.parse_json(build.read(build.ART / 'frontend-positive-2/verified-acquisition.json'))
        cls.metadata = build.parse_json(build.read(build.FRONTEND_PROBE / 'metadata.json'))
        cls.history = build.parse_json(build.read(build.ART / 'commands/frontend-positive-frontend-history/stdout'))

    def test_00_actual_import_identity_and_strict_provenance_positive(self):
        self.assertEqual(build.ACQUISITION_MANIFEST, self.binding['oci_manifest_sha256'])
        self.assertEqual(build.ACQUISITION_CONFIG, self.binding['oci_config_sha256'])
        self.assertEqual(18, len(self.binding['computed_diff_ids']))
        result = build.local_provenance(self.local_raw, self.projected, self.binding, import_only=True)
        self.assertEqual(9192, result['subject_count'])
        self.assertIsNone(result['derived_only_difference'])
        RESULTS.append({'control': 'actual-import-same-manifest-config18layers9192subjects', 'result': 'verified',
                        'scope': 'actual import-only output; no native compile'})

    def test_01_immutable_source_protocol_manifest_platform_and_store_substitutions(self):
        for name, mutate in [
            ('frontend-source-mutable-protocol', lambda x: x.update(identifier='docker-image://php:latest')),
            ('frontend-source-manifest', lambda x: x.update(identifier='oci-layout://docker.io/library/acquisition-input@sha256:' + '0' * 64)),
            ('frontend-source-store', lambda x: x['attrs'].update({'oci.store': '../unowned'})),
        ]:
            binding = copy.deepcopy(self.binding)
            op = binding['attestation']['predicate']['buildDefinition']['internalParameters']['buildConfig']['llbDefinition'][0]
            mutate(op['op']['Op']['source'])
            rejected(name, lambda binding=binding: build.frontend_source(binding))
        binding = copy.deepcopy(self.binding)
        binding['attestation']['predicate']['buildDefinition']['internalParameters']['buildConfig']['llbDefinition'][0]['op']['platform']['Architecture'] = 'arm64'
        rejected('frontend-source-platform', lambda: build.frontend_source(binding))

    def test_02_forwarding_network_target_material_and_extra_exec_substitutions(self):
        for name, key, value in [('frontend-forwarding-network', 'force-network-mode', 'default'),
                                 ('frontend-forwarding-target', 'target', 'native-build'),
                                 ('frontend-forwarding-context', 'context:acquisition-input', 'docker-image://php:latest')]:
            binding = copy.deepcopy(self.binding)
            binding['attestation']['predicate']['buildDefinition']['externalParameters']['request']['args'][key] = value
            rejected(name, lambda binding=binding: build.frontend_source(binding))
        binding = copy.deepcopy(self.binding)
        binding['attestation']['predicate']['buildDefinition']['resolvedDependencies'][0]['digest']['sha256'] = '0' * 64
        rejected('frontend-material-digest', lambda: build.frontend_source(binding))
        binding = copy.deepcopy(self.binding)
        binding['attestation']['predicate']['buildDefinition']['internalParameters']['buildConfig']['llbDefinition'].append({'id': 'unreviewed', 'op': {'Op': {'exec': {}}}})
        rejected('frontend-extra-exec', lambda: build.frontend_source(binding))

    def test_03_import_mode_has_no_predicate_difference_exemption(self):
        local = build.parse_json(self.local_raw)
        del local['predicate']['runDetails']['metadata']['buildkit_metadata']['layers']['step0:0']
        rejected('frontend-extra-predicate-exemption', lambda: build.local_provenance(json.dumps(local).encode(), self.projected, self.binding, import_only=True))

    def test_04_original_acquisition_and_consumer_context_remain_distinct(self):
        original, consumer = build.context(original=True), build.context()
        self.assertNotEqual(original['context'], consumer['context'])
        old_files = {r['path']: r for r in original['inventory']}
        new_files = {r['path']: r for r in consumer['inventory']}
        self.assertEqual(set(old_files), set(new_files))
        self.assertEqual(['Dockerfile'], [p for p in old_files if old_files[p] != new_files[p]])
        with mock.patch.object(build, 'command') as sentinel:
            rejected('frontend-context-cannot-masquerade-as-acquired-context',
                     lambda: build.validate_acquisition('acquisition', 'control-frontend-context', consumer))
            sentinel.assert_not_called()
        fake_recipe = self.fixtures / 'Dockerfile'
        fake_recipe.write_bytes(build.frontend_recipe() + b'\nRUN echo unreviewed\n')
        with mock.patch.object(build, 'RECIPE', fake_recipe), mock.patch.object(build, 'command') as sentinel:
            rejected('frontend-unreviewed-recipe', lambda: build.build('control-recipe', 'cli-candidate', 'none'))
            sentinel.assert_not_called()

    def test_05_frontend_history_substitutions(self):
        for name, mutate in [
            ('frontend-history-network', lambda h: h.update(Config={})),
            ('frontend-history-target', lambda h: h.update(Target='cli-candidate')),
            ('frontend-history-context', lambda h: h.update(Context='unowned')),
            ('frontend-history-named-input', lambda h: h['NamedContexts'][0].update(Value='oci-layout://unowned@sha256:' + '0' * 64)),
            ('frontend-history-material', lambda h: h['Materials'][0].update(Digests=['sha256:' + '0' * 64])),
            ('frontend-history-wrapper', lambda h: h['Attachments'][0].update(Digest='sha256:' + '0' * 64)),
        ]:
            history = copy.deepcopy(self.history)
            mutate(history)
            with mock.patch.object(build, 'command', return_value=(0, json.dumps(history).encode())):
                rejected(name, lambda: build.verify_frontend_consumption(self.consumed, self.metadata, 'control-history'))
        metadata = copy.deepcopy(self.metadata)
        metadata['containerimage.descriptor']['digest'] = 'sha256:' + '0' * 64
        with mock.patch.object(build, 'command') as sentinel:
            rejected('frontend-export-metadata-digest', lambda: build.verify_frontend_consumption(self.consumed, metadata, 'control-digest'))
            sentinel.assert_not_called()
        consumed = copy.deepcopy(self.consumed)
        consumed['acquisition_exec_networks'] = {'step0': 2}
        with mock.patch.object(build, 'command') as sentinel:
            rejected('frontend-import-with-run', lambda: build.verify_frontend_consumption(consumed, self.metadata, 'control-run'))
            sentinel.assert_not_called()

    def test_06_native_argv_and_gate_order_inert_only(self):
        events = []
        def gate(label, receipt):
            events.append('gate')
        def command(label, argv, **kwargs):
            events.append('command')
            self.assertEqual(build.BUILDER, argv[argv.index('--builder') + 1])
            self.assertEqual('cli-candidate', argv[argv.index('--target') + 1])
            self.assertIn('--network=none', argv)
            self.assertEqual(build.FRONTEND_INPUT, argv[argv.index('--build-context') + 1])
            self.assertEqual('native-build,cli-candidate', argv[argv.index('--no-cache-filter') + 1])
            self.assertEqual(str(build.FRONTEND_CONTEXT), argv[-1])
            return 0, b''
        label = 'frontend-inert-native-' + self.fixtures.name
        with mock.patch.object(build, 'native_gate', side_effect=gate), mock.patch.object(build, 'command', side_effect=command):
            self.assertEqual(0, build.build(label, 'cli-candidate', 'none'))
        self.assertEqual(['gate', 'command'], events)
        RESULTS.append({'control': 'inert-native-argv-after-gate', 'result': 'verified',
                        'scope': 'conditional control flow only; native command replaced and NOT executed'})
        with mock.patch.object(build, 'command') as sentinel:
            rejected('frontend-caller-context-override', lambda: build.build('control-context-override', 'cli-candidate', 'none', extra=['--build-context', 'acquisition-input=docker-image://php:latest']))
            sentinel.assert_not_called()



class OutputControls(unittest.TestCase):
    def test_checksum_manifest_duplicate_traversal_and_format(self):
        digest = '0' * 64
        for raw in [f'{digest}  ./x\n{digest}  ./x\n', f'{digest}  ./../x\n', f'{digest}  /x\n', 'bad  ./x\n']:
            with self.assertRaises(ValueError):
                build.checksum_manifest(raw.encode())
        self.assertEqual({'x': digest}, build.checksum_manifest((digest + '  ./x\n').encode()))

    def test_record_manifest_missing_extra_hash_and_symlink(self):
        fixture = build.SCRATCH / ('output-controls-' + str(time.time_ns()))
        build.owned(fixture).mkdir()
        (fixture / 'x').write_bytes(b'bound')
        (fixture / 'records.sha256').write_text(build.sha(b'bound') + '  ./x\n')
        self.assertEqual(2, len(build.verify_record_manifest(fixture, 'records.sha256')))
        (fixture / 'x').write_bytes(b'changed')
        with self.assertRaises(ValueError):
            build.verify_record_manifest(fixture, 'records.sha256')
        (fixture / 'x').write_bytes(b'bound'); (fixture / 'extra').write_bytes(b'inert')
        with self.assertRaises(ValueError):
            build.verify_record_manifest(fixture, 'records.sha256')
        (fixture / 'extra').unlink(); (fixture / 'x').unlink()
        with self.assertRaises(ValueError):
            build.verify_record_manifest(fixture, 'records.sha256')
        (fixture / 'x').symlink_to(fixture / 'records.sha256')
        with self.assertRaises(ValueError):
            build.verify_record_manifest(fixture, 'records.sha256')

    def test_single_token_system_lzf_fix_exact(self):
        original = build.read(build.REVIEWED / 'build-extensions.sh', build.PINS['build-extensions.sh'])
        corrected = build.read(build.NATIVE_HELPER, build.NATIVE_HELPER_SHA)
        self.assertEqual(1, original.count(b'--with-liblzf=/usr'))
        self.assertEqual(original.replace(b'--with-liblzf=/usr', b'--with-liblzf'), corrected)
        self.assertEqual(build.PINS['build-extensions.sh'], build.sha(build.expected_files(original=True)['inputs/build-extensions.sh']))
        self.assertEqual(build.NATIVE_HELPER_SHA, build.sha(build.expected_files()['inputs/build-extensions.sh']))
        self.assertNotEqual(build.IMPORT_CONTEXT, build.FRONTEND_CONTEXT)

    def test_runtime_feature_and_configuration_regressions(self):
        shared = [*build.MODULES, 'sodium']
        configuration = [{'path': '/usr/local/etc/php/conf.d/' + str(n) + '.ini'} for n in range(16)]
        required = build.parse_json(build.read(build.DETAIL / 'local-provenance-summary.json', build.DETAIL_PACKAGE_SHA))['required_extensions']
        gd = {k: True for k in ['FreeType Support', 'GIF Read Support', 'GIF Create Support', 'JPEG Support',
                'PNG Support', 'WBMP Support', 'XPM Support', 'XBM Support', 'WebP Support', 'AVIF Support']}
        probe = {'php_version': '8.5.8', 'sapi': 'cli', 'loaded_ini': None, 'scanned_ini': [x['path'] for x in configuration],
            'shared_modules': shared, 'modules': [x[4:] for x in required], 'versions': {}, 'gd': gd,
            'redis': {'version': '6.3.0', 'serializers': ['php', 'json'], 'compression': ['lzf', 'zstd', 'lz4']}}
        self.assertEqual(73, build.check_runtime_probe(probe, configuration, shared)['package_count'])
        cases = []
        for field, value in [('php_version', '8.5.9'), ('loaded_ini', '/other/php.ini'), ('scanned_ini', probe['scanned_ini'][::-1]),
             ('shared_modules', shared[:-1]), ('modules', probe['modules'][1:])]:
            changed = copy.deepcopy(probe); changed[field] = value; cases.append(changed)
        changed = copy.deepcopy(probe); changed['gd']['AVIF Support'] = False; cases.append(changed)
        changed = copy.deepcopy(probe); changed['redis']['compression'] = ['zstd', 'lz4']; cases.append(changed)
        for changed in cases:
            with self.assertRaises(ValueError):
                build.check_runtime_probe(changed, configuration, shared)

    def test_actual_byte_comparison_detects_one_changed_dependency(self):
        first = {'native_files': [], 'native_dependencies': [{'path': '/lib/x.so', 'type': 'regular_file', 'sha256': '0' * 64}], 'configuration': []}
        self.assertTrue(build.compare_native_bytes(first, first)['native_bytes_equal'])
        second = copy.deepcopy(first); second['native_dependencies'][0]['sha256'] = '1' * 64
        self.assertFalse(build.compare_native_bytes(first, second)['native_bytes_equal'])

    def test_typed_schema_rejects_missing_feature_and_module_config(self):
        import jsonschema
        schema = build.parse_json(build.read(build.ROOT / 'scripts/hybrid/native-build-record.schema.json'))
        jsonschema.Draft202012Validator.check_schema(schema)
        for part, value in [('compiled_features', {}), ('module', {'archive_sha256': 'bad'})]:
            subschema = schema['properties'][part] if part != 'module' else schema['$defs']['module']
            with self.assertRaises(jsonschema.ValidationError):
                jsonschema.Draft202012Validator(subschema, resolver=jsonschema.RefResolver.from_schema(schema)).validate(value)


class NativeOutputControls(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.label = 'native-resume-20261009-attempt3'
        layout = build.SCRATCH / cls.label / 'oci'
        outer = build.parse_json(build.read(layout / 'index.json'))
        index = build.parse_json(build.blob(layout, outer['manifests'][0]))
        manifest = build.parse_json(build.blob(layout, index['manifests'][0]))
        attestation = build.parse_json(build.blob(layout, index['manifests'][1]))
        cls.binding = {'manifest':manifest, 'config':build.parse_json(build.blob(layout,manifest['config'])),
            'wrapper_digest':outer['manifests'][0]['digest'], 'attestation':build.parse_json(build.blob(layout,attestation['layers'][0]))}
        cls.metadata = build.parse_json(build.read(build.SCRATCH / cls.label / 'metadata.json'))
        cls.receipt = build.context()
        cls.record = build.parse_json(build.read(build.ART / 'native-first-final-2/native-build-record.json'))

    def test_actual_native_provenance_and_source_output_schema_positive(self):
        import jsonschema
        schema = build.parse_json(build.read(build.ROOT / 'scripts/hybrid/native-build-record.schema.json'))
        jsonschema.Draft202012Validator(schema).validate(self.record)
        result = build.native_output_provenance(self.binding,self.receipt,self.metadata)
        self.assertEqual(1,result['native_exec_count'])
        self.assertEqual([2],result['native_exec_networks'])
        RESULTS.append({'control':'actual-native-provenance-record-positive','result':'verified','scope':'actual native output binding; host revalidation, no new native execution'})

    def test_actual_native_definition_substitutions_rejected(self):
        mutations = {
            'extra-operation':lambda ops:ops.append(copy.deepcopy(ops[3])),
            'changed-copy-destination':lambda ops:ops[4]['op']['Op']['file']['actions'][0]['Action']['copy'].update(dest='/app/owner.php'),
            'changed-copy-mode':lambda ops:ops[4]['op']['Op']['file']['actions'][0]['Action']['copy'].update(mode=511),
            'owner-context-whitelist':lambda ops:ops[1]['op']['Op']['source']['attrs'].update({'local.excludepatterns':'[]'}),
            'changed-exec-network':lambda ops:ops[3]['op']['Op']['exec'].update(network=0),
            'changed-compile-command':lambda ops:ops[3]['op']['Op']['exec']['meta']['args'].__setitem__(2,'inert changed command'),
            'injected-exec-env':lambda ops:ops[3]['op']['Op']['exec']['meta']['env'].append('LD_PRELOAD=/inert'),
            'added-owner-mount':lambda ops:ops[3]['op']['Op']['exec']['mounts'].append({'dest':'/app'}),
            'changed-terminal-directory':lambda ops:ops[20]['op']['Op']['file']['actions'][0]['Action']['mkdir'].update(path='/owner')}
        for name,mutation in mutations.items():
            changed=copy.deepcopy(self.binding)
            mutation(changed['attestation']['predicate']['buildDefinition']['internalParameters']['buildConfig']['llbDefinition'])
            rejected(name,lambda changed=changed:build.native_output_provenance(changed,self.receipt,self.metadata))
        changed=copy.deepcopy(self.binding)
        changed['attestation']['predicate']['buildDefinition']['externalParameters']['request']['args']['no-cache']=''
        rejected('cached-native-stages',lambda:build.native_output_provenance(changed,self.receipt,self.metadata))
        changed=copy.deepcopy(self.metadata);changed['containerimage.descriptor']['digest']='sha256:'+'0'*64
        rejected('native-wrapper-output-substitution',lambda:build.native_output_provenance(self.binding,self.receipt,changed))

    def test_actual_record_schema_substitutions_rejected(self):
        import jsonschema
        validator=jsonschema.Draft202012Validator(build.parse_json(build.read(build.ROOT/'scripts/hybrid/native-build-record.schema.json')))
        cases=[]
        for name,change in [
            ('missing-redis-join',lambda r:r['modules'].pop('redis')),
            ('invalid-output-hash',lambda r:r['modules']['gd'].update(output_sha256='invalid')),
            ('missing-config-h',lambda r:r['modules']['gd']['configuration_sha256'].pop('config.h')),
            ('missing-gd-avif',lambda r:r['compiled_features']['gd'].pop('AVIF Support')),
            ('added-startup-acceptance',lambda r:r.update(accepted=True)),
            ('old-consumer-helper',lambda r:r['source_free_check'].update(consumed_native_helper_sha256=build.PINS['build-extensions.sh'])),
            ('missing-shared-module',lambda r:r['native_files'].pop(2)),
            ('invalid-native-path-type',lambda r:r['native_dependencies'][0].update(type='directory'))]:
            record=copy.deepcopy(self.record);change(record)
            with self.assertRaises(jsonschema.ValidationError):validator.validate(record)
            RESULTS.append({'control':name,'result':'rejected','scope':'actual native record mutation; schema only'})

    def test_actual_runtime_probes_and_package_closure(self):
        probe,evidence=build.verified_probe_features(self.label,self.record['image_id'])
        self.assertEqual(5,len(evidence['container_ids']))
        self.assertEqual(73,len(self.record['evidence']['package_compatibility']['actual_lock_closure']['locked_packages']))
        self.assertEqual('8.5.8',probe['php_version'])
        self.assertTrue(build.historical_php_constraint('8.5.8','8.2 - 8.5'))
        self.assertFalse(build.historical_php_constraint('8.5.8','^8.6'))
        self.assertFalse(build.historical_php_constraint('8.5.8','8.2 - 8.4'))
        with self.assertRaises(ValueError):build.historical_php_constraint('8.5.8','unreviewed')

    def test_actual_module_source_and_generated_header_substitutions(self):
        fixture=build.SCRATCH/('native-module-controls-'+str(time.time_ns()))
        directory=fixture/'usr/local/share/edufy-native-authority/modules/bcmath'
        original=build.SCRATCH/self.label/'rootfs/usr/local/share/edufy-native-authority/modules/bcmath'
        shutil.copytree(original,directory)
        output=self.record['modules']['bcmath']['installed_path']
        destination=fixture/output[1:];destination.parent.mkdir(parents=True)
        destination.write_bytes(build.read(build.SCRATCH/self.label/'rootfs'/output[1:]))
        files=build.expected_files();php=files['inputs/php-8.5.8.tar.xz'];redis=files['inputs/redis-6.3.0.tgz']
        self.assertEqual(self.record['modules']['bcmath']['output_sha256'],build.module_output_join(fixture,'bcmath',php,redis)['output_sha256'])
        target=directory/'generated/headers/php_bcmath.h'
        target.write_bytes(build.read(target)+b'\n/* inert changed header */\n')
        records=build.checksum_manifest(build.read(directory/'records.sha256'))
        records['generated/headers/php_bcmath.h']=build.sha(build.read(target))
        (directory/'records.sha256').write_text(''.join(digest+'  ./'+name+'\n' for name,digest in sorted(records.items())))
        rejected('self-rehashed-original-header-substitution',lambda:build.module_output_join(fixture,'bcmath',php,redis))
        target.write_bytes(build.read(original/'generated/headers/php_bcmath.h'))
        records['generated/headers/php_bcmath.h']=build.sha(build.read(target))
        (directory/'source-files.sha256').write_text('0'*64+'  ./php_bcmath.h\n')
        records['source-files.sha256']=build.sha(build.read(directory/'source-files.sha256'))
        (directory/'records.sha256').write_text(''.join(digest+'  ./'+name+'\n' for name,digest in sorted(records.items())))
        rejected('self-rehashed-source-closure-substitution',lambda:build.module_output_join(fixture,'bcmath',php,redis))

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

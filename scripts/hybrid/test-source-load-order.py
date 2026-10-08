#!/usr/bin/env python3
"""Scoped native-launch review checks; no contextual source acceptance."""
import copy
import dataclasses
import importlib.util
import json
from pathlib import Path
import sys
import unittest
import uuid
from unittest import mock

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'scripts/hybrid'))
spec = importlib.util.spec_from_file_location('edufy_primary_launch', ROOT / 'scripts/hybrid/primary-launch.py')
launch = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = launch
spec.loader.exec_module(launch)
OWNED = ROOT / 'storage/hybrid/primary-launch-implementation'
TREE = OWNED / 'learning-cold'

class LaunchChecks(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.spec = launch._derive_candidate_launch(TREE)
        cls.out = OWNED / ('test-primary-' + uuid.uuid4().hex[:12])
        cls.actual = launch.execute_primary(cls.spec, cls.out)
        cls.config = launch.a.read_json(cls.out / 'before-inspect.json')
        cls.catalog = launch.a.read_json(ROOT / launch.CATALOG_PATH)
        cls.schema = launch.a.read_json(ROOT / launch.SCHEMA_PATH)
        cls.audit = json.loads(cls.spec.audit)

    def test_real_native_primary_expected_quarantine_reason(self):
        evidence = json.loads(self.actual.evidence)
        stderr = (self.out / 'stderr').read_text()
        artifact = launch.a.read_json(TREE / 'artifact.json')
        environment = dict(v.split('=', 1) for v in self.config['Config']['Env'])
        self.assertEqual(artifact['runtime'], environment['APP_RUNTIME'])
        self.assertIn(environment['APP_PROCESS'], artifact['allowed_processes'])
        self.assertEqual(environment['APP_PROCESS'], 'console')
        self.assertEqual(artifact['schema_version'], 0)
        # runtime.php's generic mismatch message is caused solely by schema 0.
        self.assertEqual(evidence['exit'], 255)
        self.assertEqual(evidence['argv'], ['/app/artisan', 'list', '--raw'])
        self.assertIn('Runtime/process does not match the artifact.', stderr)
        self.assertIn('edufy_runtime_preflight()', stderr)
        # CLI consumes the immutable shebang; native trace counts the PHP body.
        self.assertIn('/app/artisan(11)', stderr)
        self.assertNotIn('undefined function', stderr.lower())
        self.assertEqual(evidence['source_before_sha256'], evidence['source_after_sha256'])
        self.assertEqual((self.out / 'stdout').read_bytes(), b'')
        self.assertEqual(launch.a.read_json(self.out / 'cleanup.json')['exit'], 0)

    def test_pending_values_cannot_authorize_source(self):
        with self.assertRaisesRegex(ValueError, 'INDEPENDENT_REVIEW_PENDING'):
            launch.validate_current_launch(self.actual, self.spec.subject, 'learning', 'console', 'cold')
        with self.assertRaisesRegex(ValueError, 'LA_1_INDEPENDENT_REVIEW_PENDING'):
            launch._derive_launch(self.spec.subject, 'learning', 'console', 'cold')

    def test_serialized_forged_nonce_foreign_and_stale_objects(self):
        evidence = json.loads(self.actual.evidence)
        evidence['verification_nonce'] = uuid.uuid4().hex
        foreign = dataclasses.replace(self.actual)
        for value in (evidence, copy.copy(self.actual), foreign, object(), None):
            with self.subTest(value=type(value).__name__), self.assertRaisesRegex(ValueError, 'LA_FOREIGN_OR_STALE_OBJECT'):
                launch.validate_current_launch(value, self.spec.subject, 'learning', 'console', 'cold')
        with mock.patch.object(launch, '_EPOCH', 'another-epoch'):
            with self.assertRaisesRegex(ValueError, 'LA_FOREIGN_OR_STALE_OBJECT'):
                launch.validate_current_launch(self.actual, self.spec.subject, 'learning', 'console', 'cold')

    def test_no_cross_role_runtime_variant_authority(self):
        for selector in [('learning', 'http', 'cold'), ('core', 'console', 'cold'), ('learning', 'console', 'cached')]:
            with self.subTest(selector=selector), self.assertRaisesRegex(ValueError, 'LA_CONTEXT_REUSE'):
                launch.validate_current_launch(self.actual, self.spec.subject, *selector)
            with self.assertRaisesRegex(ValueError, 'LA_CONTEXT_MISSING'):
                launch._derive(self.spec.subject, *selector, True)

    def test_real_config_mutations_reject_before_startup(self):
        mutations = {
            'image': lambda x: x.update(Image='sha256:' + '0' * 64),
            'native executable': lambda x: x.update(Path='/bin/sh'),
            'argv prepend': lambda x: x.update(Args=['-dauto_prepend_file=/unsafe.php', '/app/artisan']),
            'arbitrary primary': lambda x: x.update(Args=['/app/public/index.php']),
            'cwd': lambda x: x['Config'].update(WorkingDir='/'),
            'shell entrypoint': lambda x: x['Config'].update(Entrypoint=['/bin/sh']),
            'sensitive env': lambda x: x['Config']['Env'].append('LD_PRELOAD=/unsafe.so'),
            'role env': lambda x: x['Config']['Env'].append('APP_PROCESS=http'),
            'network': lambda x: x['HostConfig'].update(NetworkMode='bridge'),
            'root writable': lambda x: x['HostConfig'].update(ReadonlyRootfs=False),
            'source writable': lambda x: x['Mounts'][0].update(RW=True),
            'foreign source': lambda x: x['Mounts'][0].update(Source=str(ROOT)),
            'mutable cache mount': lambda x: x['Mounts'].append({'Destination': '/app/bootstrap/cache', 'RW': True}),
            'published port': lambda x: x['HostConfig'].update(PortBindings={'8080/tcp': [{}]}),
            'healthcheck': lambda x: x['Config']['Healthcheck'].update(Test=['CMD', 'php', '/unsafe.php']),
        }
        launch._validate_config(self.config, self.spec)
        for name, mutate in mutations.items():
            changed = copy.deepcopy(self.config)
            mutate(changed)
            with self.subTest(name=name), self.assertRaises(ValueError):
                launch._validate_config(changed, self.spec)

    def test_actual_native_executable_ini_extension_byte_mutations(self):
        paths = launch.a.read_json(OWNED / 'native-audit/filesystem-paths.json')
        components = {x['path']: x['type'] for x in paths}
        expected = self.audit['native_bytes']
        application = self.audit['source_free']['application_paths']
        launch._validate_native_bytes(expected, expected, components, application)
        for path in ['/usr/local/bin/php', next(p for p in expected if p.endswith('.ini')), next(p for p in expected if p.endswith('.so'))]:
            changed = dict(expected)
            changed[path] = '0' * 64
            with self.subTest(path=path), self.assertRaisesRegex(ValueError, 'LA_NATIVE_BYTES_DRIFT'):
                launch._validate_native_bytes(changed, expected, components, application)
        changed = dict(components)
        changed['/usr/local/etc/php'] = '2'
        with self.assertRaisesRegex(ValueError, 'LA_NATIVE_PATH_COMPONENT'):
            launch._validate_native_bytes(expected, expected, changed, application)
        with self.assertRaisesRegex(ValueError, 'LA_FOREIGN_IMAGE_SOURCE'):
            launch._validate_native_bytes(expected, expected, components, application + [{'path': '/Modules/Foreign/a.php', 'type': '0'}])

    def test_exact_catalog_schema_and_unknown_fields(self):
        launch._schema(self.catalog, self.schema)
        paths = [[], ['startup_profiles', 'php-cli-startup-v1'], ['subjects', launch.SOURCE_REVISION, 'learning'],
                 ['subjects', launch.SOURCE_REVISION, 'learning', 'profiles', 'console', 'cold'],
                 ['subjects', launch.SOURCE_REVISION, 'learning', 'profiles', 'console', 'cold', 'cache']]
        for path in paths:
            value = copy.deepcopy(self.catalog)
            target = value
            for key in path: target = target[key]
            target['accepted'] = True
            with self.subTest(path=path), self.assertRaisesRegex(ValueError, 'LA_SCHEMA_EXTRA'):
                launch._schema(value, self.schema)

    def test_collector_complete_types_prepend_and_unknown_state_rejected(self):
        stdout = (OWNED / 'native-audit/state.stdout').read_bytes()
        state = launch.validate_state(stdout, '/diagnostic/source-load-state.php')
        self.assertEqual(launch.a.digest(launch.a.canonical(state)), self.audit['initial_state_sha256'])
        for field, value in [('schema_version', True), ('autoloaders', False), ('sapi', 'fpm-fcgi'),
                             ('user_functions', ['malicious']), ('included_files', ['/wrapper.php'])]:
            changed = json.loads(stdout)
            changed[field] = value
            data = json.dumps(changed, separators=(',', ':')).encode() + b'\n'
            with self.subTest(field=field), self.assertRaises(ValueError):
                launch.validate_state(data, '/diagnostic/source-load-state.php')
        for key in ['auto_prepend_file', 'auto_append_file', 'opcache.preload', 'opcache.file_cache', 'disable_functions']:
            changed = json.loads(stdout)
            changed['ini'][key] = '/unsafe.php'
            with self.subTest(ini=key), self.assertRaisesRegex(ValueError, 'LA_STATE_INI'):
                launch.validate_state(json.dumps(changed, separators=(',', ':')).encode() + b'\n', '/diagnostic/source-load-state.php')
        for data in [stdout + b'{}\n', stdout.replace(b'"schema_version":1', b'"schema_version":1,"schema_version":1'), stdout + b' ']:
            with self.assertRaises(ValueError): launch.validate_state(data, '/diagnostic/source-load-state.php')

    def test_source_classmap_cache_tree_mutations_never_reach_docker(self):
        for relative in ['artisan', 'vendor/composer/autoload_classmap.php', 'bootstrap/cache/evil.php']:
            path = TREE / relative
            old = path.read_bytes() if path.exists() else None
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes((old or b'<?php\n') + b'// mutation\n')
            try:
                with mock.patch.object(launch, '_docker', side_effect=AssertionError('Must reject before Docker')):
                    with self.subTest(path=relative), self.assertRaisesRegex(ValueError, 'LA_SOURCE_BEFORE_DRIFT'):
                        launch.execute_primary(self.spec, OWNED / ('negative-' + uuid.uuid4().hex[:12]))
            finally:
                if old is None: path.unlink()
                else: path.write_bytes(old)
        self.assertEqual(launch.a.canonical(launch.a.file_inventory(TREE)), self.spec.subject.inventory)

    def test_controller_hash_and_candidate_pin_drift_rejected(self):
        original = Path.read_bytes
        controller = ROOT / 'scripts/hybrid/primary-launch.py'
        def changed(path): return b'mutated controller' if path == controller else original(path)
        with mock.patch.object(Path, 'read_bytes', changed):
            with self.assertRaisesRegex(ValueError, 'LA_CONTROLLER_DRIFT'):
                launch.execute_primary(self.spec, OWNED / ('negative-controller-' + uuid.uuid4().hex[:12]))
        for key in ['CANDIDATE_CATALOG_SHA256', 'CANDIDATE_AUDIT_SHA256', 'CANDIDATE_SCHEMA_SHA256']:
            with mock.patch.object(launch, key, '0' * 64):
                with self.subTest(pin=key), self.assertRaisesRegex(ValueError, 'LA_CANDIDATE_PIN_DRIFT'):
                    launch._catalog(True)

if __name__ == '__main__':
    unittest.main(verbosity=2)

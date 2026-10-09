#!/usr/bin/env python3
"""Offline staged gate mutations and real runtime entrypoints; never owner acceptance."""
import argparse
import copy
from collections import Counter
import importlib.util
import json
from pathlib import Path
import shutil
import tempfile
import unittest

import artifacts as a

c_spec = importlib.util.spec_from_file_location('source_coverage', a.ROOT / 'scripts/hybrid/source-coverage.py')
c = importlib.util.module_from_spec(c_spec)
c_spec.loader.exec_module(c)
SCRATCH_ROOT = a.ROOT / 'storage/hybrid/source-coverage'
EVIDENCE_ROOT = a.ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/source-gate'


class ProjectionTests(unittest.TestCase):
    def test_acceptance_metadata_cannot_change_build_identity(self):
        base = {'records': {'proof': {'source': {'sha256': 'real'}, 'capability': 'coverage'}},
                'capabilities': {'source_edges_status': {'available': False}},
                'source_edges': {'edge': {'source': {'sha256': 'real'}, 'target': 'Owner\\Target', 'proof': {'sha256': 'a'}}},
                'source_edges_status': {'owner': 'pending'}, 'source_edges_coverage': {'sha256': 'future-artifact'}}
        changed = copy.deepcopy(base)
        changed['source_edges']['edge']['proof'] = {'sha256': 'b'}
        changed['source_edges_status']['owner'] = 'accepted'
        changed['source_edges_coverage']['sha256'] = 'accepted-artifact'
        self.assertEqual(a.build_projection('composition', base), a.build_projection('composition', changed))
        for mutate in (lambda d: d['records']['proof']['source'].update(sha256='other'),
                       lambda d: d['records']['proof'].update(capability='new'),
                       lambda d: d['capabilities']['source_edges_status'].update(available=True),
                       lambda d: d['source_edges']['edge'].update(target='Foreign\\Changed')):
            bad = copy.deepcopy(base)
            mutate(bad)
            self.assertNotEqual(a.build_projection('composition', base), a.build_projection('composition', bad))

    def test_production_rejects_candidate_before_any_boot(self):
        with tempfile.TemporaryDirectory(dir=SCRATCH_ROOT) as directory:
            root = Path(directory)
            a.write_json(root / 'artifact.json', {'schema_version': 0, 'source_gate_state': 'quarantined'})
            with self.assertRaisesRegex(ValueError, 'Quarantined candidate'):
                a.verify(root)

    def test_accepted_bundle_cannot_be_empty_or_forged(self):
        with tempfile.TemporaryDirectory(dir=SCRATCH_ROOT) as directory:
            root = Path(directory)
            bundle = root / 'bundle.json'
            a.write_json(bundle, {'schema_version': 1, 'profiles': {}})
            pointer = {'path': bundle.relative_to(a.ROOT).as_posix(), 'sha256': a.digest(bundle.read_bytes())}
            with self.assertRaisesRegex(ValueError, 'Exact accepted bundle profile'):
                c.verify_accepted_bundle(a.ROOT, pointer, {'owner': 'accepted'}, {})
            pointer['sha256'] = '0' * 64
            with self.assertRaisesRegex(ValueError, 'bundle bytes changed'):
                c.verify_accepted_bundle(a.ROOT, pointer, {'owner': 'accepted'}, {})


class TypedPipelineTests(unittest.TestCase):
    php = 'php'

    def test_synthetic_artifact_cannot_claim_canonical_runtime(self):
        with tempfile.TemporaryDirectory(prefix='typed-pipeline-', dir=SCRATCH_ROOT) as directory:
            root = Path(directory)
            sources = {'valid.php': '<?php true; ("strlen")("value");\n',
                       'vendor/typed/probe/Owned.php': '<?php class TypedProbe {} false;\n',
                       'vendor/autoload.php': '<?php null;\n',
                       'vendor/composer/autoload_classmap.php': "<?php return ['TypedProbe'=>__DIR__.'/../typed/probe/Owned.php'];\n",
                       'vendor/composer/autoload_psr4.php': '<?php return [];\n',
                       'vendor/composer/autoload_namespaces.php': '<?php return [];\n',
                       'vendor/composer/installed.php': "<?php return ['versions'=>['edufy/runtime-owner'=>[], 'typed/probe'=>[]]];\n"}
            for path, data in sources.items():
                target = root / path
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_text(data)
            package = {'name': 'typed/probe', 'version': '1.0.0', 'autoload': {}}
            packages = {'typed/probe': {'record_sha256': a.digest(a.canonical(package)),
                                       'tree_sha256': a.tree_sha256(root / 'vendor/typed/probe')}}
            a.write_json(root / 'composer.lock', {'packages': [package], 'packages-dev': []})
            a.write_json(root / 'vendor/composer/installed.json', {'dev': False, 'dev-package-names': [], 'packages': [package]})
            composition = {'profiles': {'owner': {'modules': ['Owner'], 'processes': {'http': {'records': [], 'providers': [], 'aliases': {}}}}},
                           'records': {}, 'capabilities': {}}
            coverage = c.scan(root, php=self.php)
            edges = {}
            for site_id, site in coverage['sites'].items():
                self.assertIn(site['resolved_target'], {'true', 'false', 'null', 'strlen'})
                edge = {'id': site_id, 'runtime': 'owner', 'source': {'path': site['path'], 'sha256': coverage['php_files'][site['path']]['sha256']},
                        'target': site['resolved_target'], 'load_stage': 'active_resolution'}
                edges[site_id] = edge
                coverage['classifications'][site_id] = {'load_stage': 'active_resolution', 'resolution': 'internal', 'edge_id': site_id}
            self.assertEqual(len(edges), 4)
            self.assertTrue(any(edge['source']['path'].startswith('vendor/typed/') for edge in edges.values()))
            self.assertTrue(any(edge['source']['path'] == 'vendor/autoload.php' for edge in edges.values()))
            source_files = [{'path': 'valid.php', 'kind': 'owner', 'owner': 'owner', 'sha256': a.digest((root / 'valid.php').read_bytes())}]
            spec = {'modules': ['Owner'], 'source_files': source_files, 'source_edges': list(edges.values()), 'source_edges_status': 'accepted'}
            a.write_json(root / 'runtime/composition.json', composition)
            a.write_json(root / 'runtime/source-coverage.json', coverage)
            spec['source_edges_coverage'] = {'path': 'runtime/source-coverage.json', 'sha256': a.digest((root / 'runtime/source-coverage.json').read_bytes())}
            a.write_json(root / 'runtime/source.json', spec)
            a.write_json(root / 'runtime/packages.json', {'packages': packages})
            a.write_json(root / 'runtime/contracts.json', {'contracts': []})
            inventory = a.file_inventory(root)
            receipt = {'schema_version': 1, 'source_gate_state': 'accepted', 'runtime': 'owner', 'files': inventory,
                       'composition_path': 'runtime/composition.json', 'composition_sha256': inventory['runtime/composition.json'],
                       'process_composition_sha256': {'http': a.digest(a.canonical({'process': composition['profiles']['owner']['processes']['http'], 'records': {}}))},
                       'packages_sha256': inventory['runtime/packages.json'], 'contracts_sha256': inventory['runtime/contracts.json'],
                       'projected_lock_sha256': inventory['composer.lock'],
                       'autoload_sha256': a.digest(a.canonical({p: h for p, h in inventory.items() if p == 'vendor/autoload.php' or p.startswith('vendor/composer/')})),
                       'config_sha256': a.digest(a.canonical({})), 'source_sha256': a.digest(a.canonical(source_files))}
            a.write_json(root / 'artifact.json', receipt)
            # Actual Composer inspection, actual scanner/internal collector and actual verify.
            # Explicit synthetic runtime: neither a forged accepted flag nor
            # perfectly self-consistent hashes can invent canonical DI authority.
            with self.assertRaisesRegex(ValueError, 'DI canonical runtime/role required'):
                a.verify(root, shutil.which('composer'), self.php)
            original = (root / 'valid.php').read_bytes()
            (root / 'valid.php').write_bytes(original + b' false;\n')
            with self.assertRaisesRegex(ValueError, 'Artifact file inventory mismatch'):
                a.verify(root, shutil.which('composer'), self.php)
            (root / 'valid.php').write_bytes(original)
            extra = dict(next(iter(edges.values())), id='unclassified-extra-edge')
            spec['source_edges'].append(extra)
            a.write_json(root / 'runtime/source.json', spec)
            receipt['files']['runtime/source.json'] = a.digest((root / 'runtime/source.json').read_bytes())
            a.write_json(root / 'artifact.json', receipt)
            with self.assertRaisesRegex(ValueError, 'DI canonical runtime/role required'):
                a.verify(root, shutil.which('composer'), self.php)


class FrameworkTests(unittest.TestCase):
    enabled = False

    @classmethod
    def setUpClass(cls):
        if not cls.enabled:
            raise unittest.SkipTest('Real framework scenarios require --framework and pinned target')
        parent = SCRATCH_ROOT
        parent.mkdir(parents=True, exist_ok=True)
        cls.temporary = tempfile.TemporaryDirectory(prefix='framework-', dir=parent)
        cls.root = Path(cls.temporary.name)
        work = cls.root / '.build-inputs'
        work.mkdir()
        for name in ('composer.json', 'composer.lock'):
            shutil.copyfile(a.ROOT / name, work / name)
        shutil.copytree(a.ROOT / 'app/Runtime', cls.root / 'app/Runtime')
        (cls.root / 'bootstrap').mkdir()
        shutil.copyfile(a.ROOT / 'bootstrap/runtime.php', cls.root / 'bootstrap/runtime.php')
        shutil.copytree(a.ROOT / 'tests/Architecture/Runtime/SourceCoverage/framework', cls.root / 'fixture')
        request = {'runtime': 'sourcefixture', 'revision': 'a' * 40,
                   'lock': (work / 'composer.lock').relative_to(a.ROOT).as_posix(),
                   'composer_json': (work / 'composer.json').relative_to(a.ROOT).as_posix(),
                   'roots': ['laravel/framework'], 'satisfiers': {}, 'autoload': {'classmap': ['app/Runtime', 'fixture']},
                   'suffix': a.digest(b'fixed-source-fixture')[:32]}
        a.write_json(work / 'input.json', request)
        plan = a.invoke_projection('plan', work / 'input.json', work, None, 'target')
        inputs_path = a.ROOT / 'storage/hybrid/source-coverage/packages/inputs-8e2ebb293e205c25b35e18534aff1db25a2dddde590b969a995baf2d0f658ce4.json'
        inputs = a.read_json(inputs_path)
        for package in plan['packages']:
            a.unpack_package(inputs_path.parent, inputs['packages'][package['name']], cls.root / 'vendor' / package['name'])
        for name in ('composer.json', 'composer.lock'):
            shutil.copyfile(work / name, cls.root / name)
        tooling = a.invoke_projection('finalize', work / 'projection.json', cls.root, None, 'target')
        cls.inspection = a.invoke_projection('inspect', work / 'input.json', cls.root, None, 'target')
        cls.packages = {p['name']: inputs['packages'][p['name']] for p in plan['packages']}
        shutil.rmtree(work)
        shutil.rmtree(cls.root / '.composer-tooling')
        cls.records = {}
        cls.providers = ['Illuminate\\Events\\EventServiceProvider', 'Illuminate\\Log\\LogServiceProvider',
                         'Illuminate\\Log\\Context\\ContextServiceProvider', 'Illuminate\\Routing\\RoutingServiceProvider',
                         'SourceGateFixture\\OwnerProvider']
        for index, provider in enumerate(cls.providers):
            path = cls.inspection['classmap'][provider]
            key = 'provider.' + str(index)
            cls.records[key] = {'id': key, 'kind': 'provider', 'target': provider, 'provider': provider,
                                'source': {'path': path, 'sha256': a.digest((cls.root / path).read_bytes())},
                                'disposition': 'active', 'capability': None, 'processes': ['http', 'console'],
                                'registration_mode': 'base' if index < 4 else 'configured'}
        provider = cls.providers[-1]
        cls.records['pending.route'] = {'id': 'pending.route', 'kind': 'route', 'target': 'pending-proof',
            'action': 'SourceGateFixture\\Controller@invoke', 'uri': 'pending-proof', 'methods': ['GET', 'HEAD'],
            'provider': provider, 'source': cls.records['provider.4']['source'],
            'disposition': 'pending_capability', 'capability': 'fixture.remote', 'processes': ['http']}
        cls.records['pending.command'] = {'id': 'pending.command', 'kind': 'command', 'target': 'source:pending',
            'class': 'SourceGateFixture\\ConsoleCommand', 'signature': 'source:pending',
            'provider': provider, 'source': cls.records['provider.4']['source'],
            'disposition': 'pending_capability', 'capability': 'fixture.remote', 'processes': ['console']}
        processes = {role: {'providers': cls.providers, 'records': list(cls.records)[:5] + [record], 'aliases': {}}
                     for role, record in [('http', 'pending.route'), ('console', 'pending.command')]}
        cls.composition = {'profiles': {'sourcefixture': {'modules': ['SourceGateFixture'], 'processes': processes}},
                           'records': cls.records, 'capabilities': {'fixture.remote': {'available': False, 'owner': 'AbsentOwner', 'reason': 'owner_protocol_pending'}}}
        cls.coverage = c.scan(cls.root, php='target')
        cls.edges = {}
        for kind, filename, record in [('route', 'Controller.php', 'pending.route'), ('command', 'ConsoleCommand.php', 'pending.command')]:
            key = 'inert.' + kind
            cls.edges[key] = {'id': key, 'runtime': 'sourcefixture', 'target': 'AbsentOwner\\MissingService',
                'source': {'path': 'fixture/' + filename, 'sha256': a.digest((cls.root / 'fixture' / filename).read_bytes())},
                'load_stage': 'inert_body', 'seam_id': key, 'operation_id': key, 'admission_record_ids': [record]}
        cls.evidence = {'tooling': tooling, 'php_files': len(cls.coverage['php_files']), 'sites': len(cls.coverage['sites']),
                        'unresolved_sites': sum(s['resolved_target'] is None for s in cls.coverage['sites'].values()),
                        'scanner': cls.coverage['scanner'],
                        'php_inventory_sha256': a.digest(a.canonical(cls.coverage['php_files'])),
                        'sites_sha256': a.digest(a.canonical(cls.coverage['sites'])),
                        'vendor_php_files': sum(p.startswith('vendor/') for p in cls.coverage['php_files']),
                        'generated_composer_php_files': sum(p.startswith('vendor/composer/') for p in cls.coverage['php_files']),
                        'parse_errors': [p for p, meta in cls.coverage['php_files'].items() if meta['parse_status'] != 'parsed'],
                        'unresolved_by_role': dict(Counter(s['token_kind'] for s in cls.coverage['sites'].values() if s['resolved_target'] is None)),
                        'unresolved_by_path_top20': Counter(s['path'] for s in cls.coverage['sites'].values() if s['resolved_target'] is None).most_common(20),
                        'framework_cases': {}, 'status': 'fixture_framework_mechanism_only_all_owner_profiles_pending'}

    @classmethod
    def tearDownClass(cls):
        if hasattr(cls, 'temporary'):
            destination = EVIDENCE_ROOT
            destination.mkdir(parents=True, exist_ok=True)
            a.write_json(destination / 'framework-mechanisms.json', cls.evidence)
            cls.temporary.cleanup()

    def test_actual_registered_route_and_console_unavailable(self):
        for role, kind in [('http', 'route'), ('console', 'command')]:
            edge = self.edges['inert.' + kind]
            requirements = c.derive_requirements(self.root, edge, self.coverage['sites'], self.inspection['classmap'], self.composition, 'sourcefixture', role)
            observed = c.trusted_execute(self.root, self.composition, 'sourcefixture', role, requirements)
            selected = self.composition['profiles']['sourcefixture']['processes'][role]
            fingerprint = c.subject_fingerprint(self.coverage, self.inspection['classmap'], self.packages,
                                                  {'process': selected, 'records': {key: self.records[key] for key in selected['records']}})
            proof = {'schema_version': 1, 'subject_sha256': fingerprint, 'seam_id': edge['seam_id'], 'operation_id': edge['operation_id'],
                     'admission_record_ids': edge['admission_record_ids'],
                     'runner': {'path': c.RUNNER.relative_to(a.ROOT).as_posix(), 'sha256': a.digest(c.RUNNER.read_bytes())},
                     'toolchain': {'php_version': '8.5.8', 'image_digest': c.IMAGE_DIGEST}, 'cases': observed['cases']}
            c.proof_schema(proof, edge, fingerprint, requirements, self.records)
            self.evidence['framework_cases'][role] = {'proof': proof, 'observation_limits': observed['observation_limits']}
            for mutate in (lambda p: p['cases'].clear(),
                           lambda p: next(iter(p['cases'].values()))['outcome']['effects'].update(callback=1),
                           lambda p: next(iter(p['cases'].values()))['outcome']['envelope']['error'].update(owner='wrong')):
                broken = copy.deepcopy(proof)
                mutate(broken)
                with self.assertRaises(ValueError):
                    c.proof_schema(broken, edge, fingerprint, requirements, self.records)

    def test_full_vendor_generated_inventory_rejects_omissions(self):
        self.assertTrue(any(path.startswith('vendor/composer/') for path in self.coverage['php_files']))
        self.assertTrue(any(path.startswith('vendor/laravel/framework/') for path in self.coverage['php_files']))
        broken = copy.deepcopy(self.coverage)
        broken['php_files'] = {k: v for k, v in broken['php_files'].items() if not k.startswith('vendor/composer/')}
        with self.assertRaisesRegex(ValueError, 'php_files differs'):
            c.verify_coverage(self.root, broken, {}, self.inspection['classmap'], {'classes': [], 'functions': [], 'constants': []}, php='target')

    def test_unsupported_container_alternate_paths_stay_rejected(self):
        edge = copy.deepcopy(self.edges['inert.route'])
        bad = copy.deepcopy(self.composition)
        bad['records']['pending.route']['kind'] = 'binding'
        with self.assertRaisesRegex(ValueError, 'Unsupported actual-entrypoint'):
            c.derive_requirements(self.root, edge, self.coverage['sites'], self.inspection['classmap'], bad, 'sourcefixture', 'http')
        bad = copy.deepcopy(self.composition)
        bad['records']['pending.route']['middleware'] = ['unreviewed']
        with self.assertRaisesRegex(ValueError, 'middleware semantics'):
            c.derive_requirements(self.root, edge, self.coverage['sites'], self.inspection['classmap'], bad, 'sourcefixture', 'http')

    def test_missing_alternate_registration_and_http_case_are_rejected(self):
        edge = self.edges['inert.route']
        bad = copy.deepcopy(self.composition)
        bad['records']['route.alias'] = dict(bad['records']['pending.route'], id='route.alias', target='alias', uri='alias')
        with self.assertRaisesRegex(ValueError, 'independently derived admission'):
            c.derive_requirements(self.root, edge, self.coverage['sites'], self.inspection['classmap'], bad, 'sourcefixture', 'http')
        requirements = c.derive_requirements(self.root, edge, self.coverage['sites'], self.inspection['classmap'], self.composition, 'sourcefixture', 'http')
        self.assertEqual({case['entrypoint']['http_method'] for case in requirements.values()}, {'GET', 'HEAD'})

    def test_accepted_incomplete_artifact_and_failed_promotion_stay_closed(self):
        root = self.root
        source_files = [{'path': path, 'sha256': a.digest((root / path).read_bytes()), 'kind': 'technical', 'owner': 'sourcefixture'}
                        for path in a.file_inventory(root) if path.endswith('.php') and not path.startswith('vendor/')]
        spec = {'modules': ['SourceGateFixture'], 'source_files': source_files, 'source_edges': [], 'source_edges_status': 'accepted'}
        a.write_json(root / 'runtime/composition.json', self.composition)
        a.write_json(root / 'runtime/packages.json', {'schema_version': 1, 'packages': self.packages})
        a.write_json(root / 'runtime/contracts.json', {'schema_version': 1, 'contracts': []})
        empty = {'scanner': self.coverage['scanner'], 'php_files': {}, 'sites': {}, 'classifications': {}, 'di': self.coverage['di']}
        a.write_json(root / 'runtime/source-coverage.json', empty)
        spec['source_edges_coverage'] = {'path': 'runtime/source-coverage.json', 'sha256': a.digest((root / 'runtime/source-coverage.json').read_bytes())}
        a.write_json(root / 'runtime/source.json', spec)
        inventory = a.file_inventory(root)
        inventory.pop('artifact.json', None)
        autoload = {p: h for p, h in inventory.items() if p == 'vendor/autoload.php' or p.startswith('vendor/composer/')}
        receipt = {'schema_version': 1, 'source_gate_state': 'accepted', 'runtime': 'sourcefixture',
            'allowed_processes': ['http', 'console'], 'revision': 'a' * 40, 'files': inventory,
            'composition_path': 'runtime/composition.json', 'composition_sha256': inventory['runtime/composition.json'],
            'process_composition_sha256': {role: a.digest(a.canonical({'process': process,
                'records': {key: self.records[key] for key in process['records']}}))
                for role, process in self.composition['profiles']['sourcefixture']['processes'].items()},
            'packages_sha256': inventory['runtime/packages.json'], 'contracts_sha256': inventory['runtime/contracts.json'],
            'projected_lock_sha256': inventory['composer.lock'], 'autoload_sha256': a.digest(a.canonical(autoload)),
            'config_sha256': a.digest(a.canonical({})), 'source_sha256': a.digest(a.canonical(source_files))}
        a.write_json(root / 'artifact.json', receipt)
        with self.assertRaisesRegex(ValueError, 'php_files differs'):
            a.verify(root, php='target')
        receipt.update(schema_version=0, source_gate_state='quarantined')
        a.write_json(root / 'artifact.json', receipt)
        a.verify(root, php='target', _candidate=True)
        before_php = {p: a.digest((root / p).read_bytes()) for p in inventory if p.endswith('.php')}
        with self.assertRaisesRegex(ValueError, 'php_files differs'):
            a.promote(root, root / 'runtime/source-coverage.json', None, php='target')
        self.assertEqual(a.read_json(root / 'artifact.json')['schema_version'], 0)
        self.assertEqual(before_php, {p: a.digest((root / p).read_bytes()) for p in before_php})
        with self.assertRaisesRegex(ValueError, 'Quarantined candidate'):
            a.verify(root, php='target')
        self.evidence['accepted_incomplete_artifact_rejected'] = True
        self.evidence['failed_promotion_kept_schema0_php_unchanged'] = True


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--framework', action='store_true')
    parser.add_argument('--php', default='php')
    parser.add_argument('--scratch-root')
    parser.add_argument('--evidence-root')
    args, rest = parser.parse_known_args()
    if args.scratch_root:
        SCRATCH_ROOT = a.local(args.scratch_root, exists=False)
        c.SCRATCH_ROOT = SCRATCH_ROOT
        a.source_coverage_api().SCRATCH_ROOT = SCRATCH_ROOT
    if args.evidence_root:
        EVIDENCE_ROOT = a.local(args.evidence_root, exists=False)
    SCRATCH_ROOT.mkdir(parents=True, exist_ok=True)
    FrameworkTests.enabled = args.framework
    TypedPipelineTests.php = args.php
    unittest.main(argv=[__file__, *rest])

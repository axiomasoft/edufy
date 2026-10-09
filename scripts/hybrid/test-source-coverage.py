#!/usr/bin/env python3
"""Task-owned, offline mutation probes; no product boot, database or network."""
import argparse
import copy
import importlib.util
import json
from pathlib import Path
import shutil
import tempfile
import unittest

from artifacts import ROOT, canonical, digest, target_php

spec = importlib.util.spec_from_file_location('source_coverage', ROOT / 'scripts/hybrid/source-coverage.py')
coverage_api = importlib.util.module_from_spec(spec)
spec.loader.exec_module(coverage_api)


class CoverageTests(unittest.TestCase):
    php = 'php'
    scans = {}

    @classmethod
    def setUpClass(cls):
        parent = coverage_api.SCRATCH_ROOT
        parent.mkdir(parents=True, exist_ok=True)
        cls.temporary = tempfile.TemporaryDirectory(prefix='test-', dir=parent)
        cls.root = Path(cls.temporary.name)
        cls.fixture = ROOT / 'tests/Architecture/Runtime/SourceCoverage'
        for name in ('syntax.php', 'included.php'):
            shutil.copyfile(cls.fixture / name, cls.root / name)
        # Synthetic field metadata uses an actual builtin inert identity. Unknown
        # user attributes are now independently rejected by the DI consumer.
        syntax = cls.root / 'syntax.php'
        syntax.write_text(syntax.read_text().replace('Fixture\\Attribute', 'SensitiveParameter'))
        cls.scanned, source_symbols = coverage_api._analysis(cls.root, php=cls.php)
        cls.good = copy.deepcopy(cls.scanned)
        cls.edges = {}
        cls.classmap = {}
        cls.internal = coverage_api.internal_symbols(php=cls.php)
        for site_id, site in cls.good['sites'].items():
            kind, target = site['token_kind'], site['resolved_target']
            if kind in coverage_api.NONLOADING:
                cls.good['classifications'][site_id] = {'load_stage': 'declaration', 'resolution': 'nonloading',
                                                       'nonloading_reason': coverage_api.NONLOADING[kind]}
                continue
            if target is None:
                raise AssertionError('Unexpected unresolved positive fixture site: ' + repr(site))
            resolution = 'source' if source_symbols['lookups'].get(site_id, {}).get('status') in {'same_file_function', 'same_file_prior_const'} else 'include' if kind == 'include' else 'alias' if target == 'named.alias' else 'internal' if kind in {'function_call', 'constant'} else 'classmap'
            edge_target = 'Fixture\\Aliased' if resolution == 'alias' else target
            if resolution in {'classmap', 'alias'}:
                cls.classmap[edge_target] = 'included.php'
            stage = 'declaration' if kind in {'inheritance', 'trait', 'attribute', 'type'} or kind.startswith('declaration_') else 'active_resolution'
            cls.edges[site_id] = {'source': {'path': site['path'], 'sha256': cls.good['php_files'][site['path']]['sha256']},
                                  'target': edge_target, 'load_stage': stage}
            cls.good['classifications'][site_id] = {'load_stage': stage, 'resolution': resolution, 'edge_id': site_id}

    @classmethod
    def tearDownClass(cls):
        cls.temporary.cleanup()

    def verify(self, data=None, edges=None):
        return coverage_api.verify_coverage(self.root, data or self.good, self.edges if edges is None else edges,
            self.classmap, self.internal, php=self.php,
            process_composition={'process': {'aliases': {'named.alias': 'Fixture\\Aliased'}}})

    def test_positive_floor_exact_recomputation(self):
        result = self.verify()
        self.assertEqual(result['php_files'], 2)
        self.assertEqual(result['sites'], len(self.good['sites']))
        self.assertEqual(result['status'], 'source_coverage_verified')

    def test_nonloading_marker_cannot_hide_resolver_consumption(self):
        consumed = next(k for k, s in self.good['sites'].items() if s['token_kind'] == 'class_string_consumed')
        self.reject(lambda d, e: d['classifications'][consumed].update(resolution='nonloading',
                    nonloading_reason='syntactic_class_literal'))

    def test_alias_change_and_unclosed_edge_are_rejected(self):
        alias = next(k for k, c in self.good['classifications'].items() if c['resolution'] == 'alias')
        self.reject(lambda d, e: e[alias].update(target='Fixture\\Forged'))
        loading = next(k for k, c in self.good['classifications'].items() if c['resolution'] == 'classmap')
        self.reject(lambda d, e: e[loading].update(target='Foreign\\Absent'))

    def test_json_inert_proof_cannot_accept_body(self):
        loading = next(k for k, s in self.good['sites'].items() if s['token_kind'] == 'new')
        data, edges = copy.deepcopy(self.good), copy.deepcopy(self.edges)
        data['classifications'][loading]['load_stage'] = 'inert_body'
        edges[loading].update(load_stage='inert_body', seam_id='named.seam', operation_id='named.operation',
                             admission_record_ids=['real.record'], proof={'path': 'fake.json', 'sha256': '0' * 64})
        with self.assertRaisesRegex(ValueError, 'actual.*pending|Actual.*pending'):
            self.verify(data, edges)

    def test_declaration_cannot_be_inert(self):
        site_id = next(k for k, s in self.good['sites'].items() if s['token_kind'] == 'inheritance')
        data, edges = copy.deepcopy(self.good), copy.deepcopy(self.edges)
        data['classifications'][site_id]['load_stage'] = 'inert_body'
        edges[site_id]['load_stage'] = 'inert_body'
        with self.assertRaisesRegex(ValueError, 'Declaration dependency'):
            self.verify(data, edges)

    def test_actual_alias_and_added_zero_reference_file_drift(self):
        source = self.root / 'syntax.php'
        original = source.read_bytes()
        try:
            source.write_bytes(original.replace(b'Helper as Alias', b'Changed as Alias'))
            with self.assertRaisesRegex(ValueError, 'staged bytes'):
                self.verify()
        finally:
            source.write_bytes(original)
        extra = self.root / 'extra.php'
        try:
            extra.write_text('<?php $zero = 1;')
            with self.assertRaisesRegex(ValueError, 'staged bytes'):
                self.verify()
        finally:
            extra.unlink()

    def test_semantic_proof_floor_requires_cases_outcomes_and_subject(self):
        runner = self.root / 'included.php'
        fingerprint = coverage_api.subject_fingerprint(self.good, self.classmap, {}, {'process': {}})
        edge = {'seam_id': 'owner.seam', 'operation_id': 'owner.operation', 'admission_record_ids': ['owner.job']}
        record = {'kind': 'job', 'target': 'Owner\\Job', 'disposition': 'pending_capability', 'capability': 'owner.pending'}
        envelope = {'error': {'code': 'capability_unavailable', 'operation': 'owner.operation', 'owner': 'owner', 'reason': 'implementation_pending'}}
        requirements = {scenario: {'admission_record_id': 'owner.job', 'entrypoint': {'kind': 'job', 'target': 'Owner\\Job'},
                        'scenario': scenario, 'capability': 'owner.pending', 'envelope': envelope,
                        'foreign_paths': ['Modules/Foreign/Job.php'], 'foreign_classes': ['Foreign\\Job']}
                        for scenario in ('invoke', 'alias', 'nested', 'failure', 'retry', 'sync')}
        outcome = {'exception': 'App\\Runtime\\CapabilityUnavailable', 'envelope': envelope,
                   'foreign_source_absent': True, 'foreign_class_absent': True,
                   'foreign_autoload_attempts': 0,
                   'effects': {k: 0 for k in ('constructor', 'callback', 'serialize', 'unserialize', 'failed', 'db', 'network', 'dispatch')}}
        proof = {'schema_version': 1, 'subject_sha256': fingerprint, **edge,
                 'runner': {'path': runner.relative_to(ROOT).as_posix(), 'sha256': digest(runner.read_bytes())},
                 'toolchain': {'php_version': '8.5.8', 'image_digest': 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'},
                 'cases': {k: {'requirement': v, 'outcome': copy.deepcopy(outcome)} for k, v in requirements.items()}}
        validate = lambda value: coverage_api.proof_schema(value, edge, fingerprint, requirements, {'owner.job': record})
        self.assertEqual(validate(proof)['status'], 'semantic_schema_only_harness_pending')
        mutations = [lambda p: p['cases'].pop('failure'), lambda p: p.update(subject_sha256='0' * 64),
                     lambda p: p['runner'].update(sha256='0' * 64),
                     lambda p: p['cases']['invoke']['outcome'].update(exception='RuntimeException'),
                     lambda p: p['cases']['sync']['outcome']['effects'].update(unserialize=1),
                     lambda p: p['cases']['alias']['requirement']['entrypoint'].update(target='ForgedAlias'),
                     lambda p: p['cases']['retry']['outcome'].update(foreign_autoload_attempts=1),
                     lambda p: p['cases']['invoke']['outcome']['envelope']['error'].update(operation='wrong.operation')]
        for mutation in mutations:
            broken = copy.deepcopy(proof)
            mutation(broken)
            with self.assertRaises(ValueError):
                validate(broken)

    def reject(self, mutation):
        data, edges = copy.deepcopy(self.good), copy.deepcopy(self.edges)
        mutation(data, edges)
        with self.assertRaises(ValueError):
            self.verify(data, edges)

    def test_scanner_has_zero_reference_files_and_does_not_execute(self):
        self.assertEqual(self.scanned['php_files']['included.php']['site_ids'], [])
        self.assertEqual(self.scanned['php_files']['included.php']['sites_digest'], digest(canonical({})))
        self.assertFalse((self.root / 'EXECUTED').exists())
        kinds = {s['token_kind'] for s in self.scanned['sites'].values()}
        self.assertTrue({'import_only', 'trait', 'inheritance', 'attribute', 'type_metadata_name', 'new',
                         'class_string_literal', 'class_string_consumed', 'resolver_argument', 'include',
                         'declaration_new', 'declaration_class_constant', 'declaration_class_string_literal'} <= kinds)
        self.assertIn('Foreign\\Group\\Helper', {s['resolved_target'] for s in self.scanned['sites'].values()})
        for path, record in self.scanned['php_files'].items():
            sites = {key: self.scanned['sites'][key] for key in record['site_ids']}
            self.assertEqual(record['sites_digest'], digest(canonical(sites)))
            for site in sites.values():
                start, end = site['byte_span']
                self.assertGreater(end, start)
                self.assertLessEqual(end, len((self.root / path).read_bytes()))

    def test_remove_file_site_classification_edge_and_change_hash_or_span(self):
        site_id = next(iter(self.good['sites']))
        edge_id = next(iter(self.edges))
        mutations = [lambda d, e: d['php_files'].pop('included.php'),
                     lambda d, e: d['sites'].pop(site_id),
                     lambda d, e: d['classifications'].pop(site_id),
                     lambda d, e: e.pop(edge_id),
                     lambda d, e: d['php_files']['syntax.php'].update(sha256='0' * 64),
                     lambda d, e: d['sites'][site_id].update(byte_span=[0, 1]),
                     lambda d, e: d['scanner'].update(sha256='0' * 64),
                     lambda d, e: d['sites'][site_id].update(resolved_target='Forged\\Alias')]
        for mutation in mutations:
            with self.subTest(mutation=mutation):
                self.reject(mutation)

    def test_unknown_site_field_line_is_rejected(self):
        self.reject(lambda d, e: next(iter(d['sites'].values())).update(line=1))

    def test_pending_dynamic_and_parser_uncertainty(self):
        with tempfile.TemporaryDirectory(prefix='dynamic-', dir=self.root.parent) as directory:
            root = Path(directory)
            shutil.copyfile(self.fixture / 'dynamic.php', root / 'dynamic.php')
            scanned = copy.deepcopy(coverage_api.scan(root, php=self.php))
            kinds = {site['token_kind'] for site in scanned['sites'].values()}
            self.assertTrue({'dynamic_class', 'dynamic_function', 'dynamic_method', 'include', 'resolver_argument'} <= kinds)
            self.assertTrue(all(site['resolved_target'] is None or site['token_kind'] == 'namespace_marker'
                                for site in scanned['sites'].values()))
            edges = {}
            for site_id, site in scanned['sites'].items():
                if site['token_kind'] in coverage_api.NONLOADING:
                    scanned['classifications'][site_id] = {'load_stage': 'boot', 'resolution': 'nonloading',
                        'nonloading_reason': coverage_api.NONLOADING[site['token_kind']]}
                else:
                    scanned['classifications'][site_id] = {'load_stage': 'boot', 'resolution': 'classmap', 'edge_id': site_id}
                    edges[site_id] = {'load_stage': 'boot', 'target': 'Claimed\\Target',
                        'source': {'path': site['path'], 'sha256': scanned['php_files'][site['path']]['sha256']}}
            with self.assertRaisesRegex(ValueError, 'Unresolved dynamic/name target|DI runtime/role/canonical'):
                coverage_api.verify_coverage(root, scanned, edges, {}, self.internal, php=self.php)
            (root / 'broken.php').write_text('<?php class Broken {')
            broken = coverage_api.scan(root, php=self.php)
            self.assertEqual(broken['php_files']['broken.php']['parse_status'], 'parse_error')
            with self.assertRaisesRegex(ValueError, 'parse uncertainty'):
                coverage_api.verify_coverage(root, broken, {}, {}, self.internal, php=self.php)

    def test_lexical_and_literal_resolution_without_runtime_guessing(self):
        with tempfile.TemporaryDirectory(prefix='lexical-', dir=self.root.parent) as directory:
            root = Path(directory)
            (root / 'lexical.php').write_text(r'''<?php namespace Boundary;
                class Subject extends \stdClass {
                    public function run() { new self; parent::missing(); static::missing();
                        new ('Boundary\\Subject'); ('strlen')('value'); new $unknown; }
                }
                trait Reusable { public function run() { new self; } }
            ''')
            scan = coverage_api.scan(root, php=self.php)
            sites = list(scan['sites'].values())
            self.assertTrue(any(s['token_kind'] == 'new' and s['resolved_target'] == 'Boundary\\Subject' for s in sites))
            self.assertTrue(any(s['token_kind'] == 'static_access' and s['resolved_target'] == 'stdClass' for s in sites))
            self.assertTrue(any(s['token_kind'] == 'dynamic_class' and s['resolved_target'] == 'Boundary\\Subject' for s in sites))
            self.assertTrue(any(s['token_kind'] == 'dynamic_function' and s['resolved_target'] == 'strlen' for s in sites))
            self.assertTrue(any(s['token_kind'] == 'static_access' and s['resolved_target'] is None for s in sites))
            self.assertTrue(any(s['token_kind'] == 'dynamic_class' and s['resolved_target'] is None for s in sites))
            self.assertTrue(any(s['enclosing_symbol'] == 'Boundary\\Reusable::run' and s['resolved_target'] is None for s in sites))

    def test_signature_metadata_does_not_hide_loading_expressions(self):
        with tempfile.TemporaryDirectory(prefix='metadata-', dir=self.root.parent) as directory:
            root = Path(directory)
            (root / 'metadata.php').write_text(r'''<?php
                class MetadataSubject extends \UnknownBase implements \UnknownContract {
                    public \UnknownProperty|false|null $value = null;
                    public function take(\UnknownArgument|false|null $value = null): \UnknownReturn|false|null { return null; }
                    public function effect($value = \UnknownDefault::VALUE) { return new \UnknownConstruction; }
                }
            ''')
            scanned = coverage_api.scan(root, php=self.php)
            sites = list(scanned['sites'].values())
            metadata = {site['resolved_target'] for site in sites if site['token_kind'] == 'type_metadata_name'}
            self.assertEqual(metadata, {'UnknownProperty', 'UnknownArgument', 'UnknownReturn'})
            loading = {site['resolved_target']: site['token_kind'] for site in sites
                       if site['resolved_target'] in {'UnknownBase', 'UnknownContract', 'UnknownDefault', 'UnknownConstruction'}}
            self.assertEqual(loading, {'UnknownBase': 'inheritance', 'UnknownContract': 'inheritance',
                                      'UnknownDefault': 'declaration_class_constant', 'UnknownConstruction': 'new'})
            for kind in loading.values():
                self.assertNotIn(kind, coverage_api.NONLOADING)

    def test_private_scan_epoch_rehashes_bytes_and_rejects_mutated_symbols(self):
        with tempfile.TemporaryDirectory(prefix='scan-epoch-', dir=self.root.parent) as directory:
            root = Path(directory)
            source = root / 'epoch.php'
            source.write_text('<?php class EpochFirst {}')
            first, symbols, native = coverage_api._analysis(root, php=self.php, _include_native=True)
            unchanged, _, unchanged_native = coverage_api._analysis(root, php=self.php, _include_native=True)
            self.assertIs(unchanged, first)
            self.assertIs(unchanged_native, native)
            source.write_text('<?php class EpochSecond {}')
            changed, symbols, _ = coverage_api._analysis(root, php=self.php, _include_native=True)
            self.assertIsNot(changed, first)
            self.assertNotEqual(changed['php_files'], first['php_files'])
            symbols['schema_version'] = 99
            with self.assertRaisesRegex(ValueError, 'Cached source symbols changed'):
                coverage_api._analysis(root, php=self.php)

    def test_reuse_requires_a_successful_actual_staged_consumer(self):
        with self.assertRaisesRegex(ValueError, 'Real successful staged consumer'):
            coverage_api.verify_reused_staged(self.root, self.good, self.edges, {'profiles': {}, 'records': {}},
                                             'unissued', 'console', {'classmap': self.classmap}, {}, php=self.php)

    def test_event_identifier_has_only_per_site_contextual_nonloading_role(self):
        with tempfile.TemporaryDirectory(prefix='event-', dir=self.root.parent) as directory:
            root = Path(directory)
            (root / 'event.php').write_text(r'''<?php
                use Illuminate\Support\Facades\Event;
                Event::listen('AbsentOwner\\Event', static function () {});
                app('AbsentOwner\\Event');
            ''')
            scan = coverage_api.scan(root, php=self.php)
            kinds = {s['token_kind'] for s in scan['sites'].values() if s['resolved_target'] == 'AbsentOwner\\Event'}
            self.assertTrue({'event_name_literal', 'string_target', 'resolver_argument'} <= kinds)


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--php', default='php')
    parser.add_argument('--scratch-root')
    args, remaining = parser.parse_known_args()
    CoverageTests.php = args.php
    if args.scratch_root:
        coverage_api.SCRATCH_ROOT = ROOT / args.scratch_root
    unittest.main(argv=[__file__, *remaining])

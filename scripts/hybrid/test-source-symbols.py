#!/usr/bin/env python3
"""Owned offline source-symbol probes: no product autoload, database or network."""
import argparse
import copy
import json
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch
import jsonschema

from artifacts import ROOT, source_coverage_api, target_php

c = source_coverage_api()
SCRATCH = ROOT / 'storage/hybrid/source-symbol-resolver'
c.SCRATCH_ROOT = SCRATCH


class SymbolTests(unittest.TestCase):
    php = 'php'

    def setUp(self):
        SCRATCH.mkdir(parents=True, exist_ok=True)
        self.temporary = tempfile.TemporaryDirectory(prefix='symbols-', dir=SCRATCH)
        self.root = Path(self.temporary.name)
        self.addCleanup(self.temporary.cleanup)

    def analyze(self, source, extra=None):
        (self.root / 'calls.php').write_text(source)
        for path, text in (extra or {}).items():
            (self.root / path).write_text(text)
        return c._analysis(self.root, php=self.php, scratch=SCRATCH)

    def lookup(self, coverage, symbols, spelling):
        for site_id, site in coverage['sites'].items():
            if site_id in symbols['lookups'] and (self.root / site['path']).read_text()[slice(*site['byte_span'])] == spelling:
                return site, symbols['lookups'][site_id]
        self.fail('Missing exact lexical site ' + spelling)

    def classify(self, coverage, symbols, *, forge=False):
        data = copy.deepcopy(coverage)
        edges = {}
        for site_id, site in data['sites'].items():
            kind = site['token_kind']
            if kind in c.NONLOADING:
                data['classifications'][site_id] = {'load_stage': 'declaration', 'resolution': 'nonloading',
                    'nonloading_reason': c.NONLOADING[kind]}
                continue
            status = symbols['lookups'].get(site_id, {}).get('status')
            resolution = 'source' if forge or status in {'same_file_function', 'same_file_prior_const'} else 'internal'
            stage = 'declaration' if kind.startswith('declaration_') else 'active_resolution'
            data['classifications'][site_id] = {'load_stage': stage, 'resolution': resolution, 'edge_id': site_id}
            edges[site_id] = {'source': {'path': site['path'], 'sha256': data['php_files'][site['path']]['sha256']},
                'target': site['resolved_target'], 'load_stage': stage}
        return data, edges

    def gate(self, coverage, edges):
        composition = {'profiles': {'fixture': {'processes': {'http': {'records': [], 'aliases': {}}}}}, 'records': {}}
        return c.verify_staged_gate(self.root, coverage, edges, composition, 'fixture', {'classmap': {}}, {},
            php=self.php, scratch=SCRATCH)

    def test_forward_namespace_shadow_is_source_not_global_native(self):
        cov, symbols = self.analyze('<?php namespace Shadow; strlen("x"); function strlen($x){ return 99; }')
        site, lookup = self.lookup(cov, symbols, 'strlen')
        self.assertEqual((site['resolved_target'], lookup['status']), ('Shadow\\strlen', 'same_file_function'))
        good, edges = self.classify(cov, symbols)
        self.assertEqual(self.gate(good, edges)['status'], 'staged_source_verified')
        good['classifications'][next(k for k, v in cov['sites'].items() if v == site)]['resolution'] = 'internal'
        with self.assertRaises(ValueError):
            self.gate(good, edges)

    def test_native_fallback_exact_import_group_qualified_and_relative(self):
        cov, symbols = self.analyze(r'''<?php namespace Lookup;
            use function strlen as length; use function Fixture\{foo as alias};
            use const PHP_VERSION as VERSION; use const Fixture\{VALUE as imported};
            length('x'); strlen('x'); alias(); qualified\strlen('x'); namespace\strlen('x');
            VERSION; imported; PHP_VERSION; new strlen(); namespace\true;
        ''')
        for spelling, target in [('length', 'strlen'), ('strlen', 'strlen'), ('alias', 'Fixture\\foo'),
                ('qualified\\strlen', 'Lookup\\qualified\\strlen'), ('namespace\\strlen', 'Lookup\\strlen'),
                ('VERSION', 'PHP_VERSION'), ('imported', 'Fixture\\VALUE'), ('PHP_VERSION', 'PHP_VERSION')]:
            site, lookup = self.lookup(cov, symbols, spelling)
            self.assertEqual(site['resolved_target'], target)
            self.assertEqual(len(lookup['candidates']), 2 if spelling in {'strlen', 'PHP_VERSION'} else 1)
        self.assertTrue(any(s['token_kind'] == 'new' and s['resolved_target'] == 'Lookup\\strlen' for s in cov['sites'].values()))
        self.assertEqual(self.lookup(cov, symbols, 'namespace\\true')[0]['resolved_target'], 'Lookup\\true')

    def test_conditional_nested_and_other_file_declarations_block_fallback(self):
        cov, symbols = self.analyze(r'''<?php namespace Pending;
            if(false){function strlen($x){}} function outer(){function count($x){}}
            strlen('x'); count([]); trim('x');
        ''', {'unloaded.php': '<?php namespace Pending; function trim($x){}'})
        for spelling in ['strlen', 'count', 'trim']:
            site, lookup = self.lookup(cov, symbols, spelling)
            self.assertIsNone(site['resolved_target'])
            self.assertEqual(lookup['status'], 'namespace_availability_pending')
        good, edges = self.classify(cov, symbols, forge=True)
        with self.assertRaises(ValueError):
            self.gate(good, edges)

    def test_same_file_prior_const_and_body_before_const(self):
        cov, symbols = self.analyze(r'''<?php namespace Values;
            BEFORE; const BEFORE=1; BEFORE;
            function body(){ return BODY; } const BODY=2;
        ''')
        before = sorted((s['byte_span'][0], symbols['lookups'][key]['status']) for key, s in cov['sites'].items()
            if key in symbols['lookups'] and 'Values\\BEFORE' in symbols['lookups'][key]['candidates'])
        self.assertEqual([v for _, v in before], ['namespace_availability_pending', 'same_file_prior_const'])
        self.assertEqual(self.lookup(cov, symbols, 'BODY')[1]['status'], 'namespace_availability_pending')
        cov, symbols = self.analyze('<?php namespace Values; const VALUE=1; VALUE;')
        self.assertEqual(self.gate(*self.classify(cov, symbols))['status'], 'staged_source_verified')

    def test_goto_skipped_const_keeps_pending_and_forgery_rejects(self):
        cov, symbols = self.analyze('<?php namespace Jump; goto done; const VALUE=1; done: \\Jump\\VALUE;')
        site, lookup = self.lookup(cov, symbols, '\\Jump\\VALUE')
        self.assertEqual((site['resolved_target'], lookup['status']), ('Jump\\VALUE', 'exact_name_availability_pending'))
        with self.assertRaisesRegex(ValueError, 'Unproven source symbol availability'):
            self.gate(*self.classify(cov, symbols, forge=True))
        result = target_php([str(self.root / 'calls.php')], SCRATCH) if self.php == 'target' else subprocess.run(
            [self.php, str(self.root / 'calls.php')], text=True, capture_output=True)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('Undefined constant', result.stderr + result.stdout)

    def test_constant_namespace_case_terminal_case_and_class_const_distinct(self):
        cov, symbols = self.analyze(r'''<?php namespace CaseSpace; const Mixed=1;
            \casespace\Mixed; \CaseSpace\mixed; class Holder{const OTHER=2;} OTHER;
        ''')
        self.assertEqual(self.lookup(cov, symbols, '\\casespace\\Mixed')[1]['status'], 'same_file_prior_const')
        self.assertEqual(self.lookup(cov, symbols, '\\CaseSpace\\mixed')[1]['status'], 'missing')
        self.assertNotIn('casespace\\OTHER', symbols['constants'])
        self.assertIsNone(self.lookup(cov, symbols, 'OTHER')[0]['resolved_target'])

    def test_literal_define_is_pending_and_dynamic_producers_are_explicit(self):
        cov, symbols = self.analyze(r'''<?php namespace Defined;
            define('Defined\PHP_VERSION', 'shadow'); PHP_VERSION;
            define($name, 1); eval($bytes); require $path;
        ''')
        self.assertIsNone(self.lookup(cov, symbols, 'PHP_VERSION')[0]['resolved_target'])
        self.assertEqual(symbols['constants']['defined\\PHP_VERSION'][0]['availability'], 'runtime_define')
        self.assertEqual({p['mechanism'] for p in symbols['runtime_producers']}, {'dynamic_define', 'eval', 'include_load'})
        cov, symbols = self.analyze("<?php namespace AliasDefine; use function define as reg; reg('AliasDefine\\PHP_VERSION', 1); PHP_VERSION;")
        self.assertIsNone(self.lookup(cov, symbols, 'PHP_VERSION')[0]['resolved_target'])
        cov, symbols = self.analyze('<?php eval($bytes);')
        with self.assertRaisesRegex(ValueError, 'Unaudited runtime symbol/callback producer'):
            self.gate(*self.classify(cov, symbols))
        cov, symbols = self.analyze("<?php call_user_func('define', $name, 1);")
        with self.assertRaisesRegex(ValueError, 'Unaudited runtime symbol/callback producer'):
            self.gate(*self.classify(cov, symbols))

    def test_function_case_and_literal_dynamic_callable_ignore_imports(self):
        cov, symbols = self.analyze(r'''<?php namespace Calls; use function Unknown\strlen;
            function LOCAL(){} local(); ('strlen')('x');
        ''')
        self.assertEqual(self.lookup(cov, symbols, 'local')[0]['resolved_target'], 'Calls\\LOCAL')
        dynamic = next(s for s in cov['sites'].values() if s['token_kind'] == 'dynamic_function')
        self.assertEqual(dynamic['resolved_target'], 'strlen')

    def test_source_native_collector_and_unclassified_drift_reject(self):
        cov, symbols = self.analyze('<?php namespace Drift; strlen("x");')
        good, edges = self.classify(cov, symbols)
        self.assertEqual(self.gate(good, edges)['status'], 'staged_source_verified')
        missing = copy.deepcopy(good)
        missing['classifications'].pop(next(k for k, s in good['sites'].items() if s['token_kind'] == 'function_call'))
        with self.assertRaisesRegex(ValueError, 'Exact site classifications'):
            self.gate(missing, edges)
        native = c.internal_symbols(php=self.php, scratch=SCRATCH)
        native['functions'].remove('strlen')
        with patch.object(c, 'internal_symbols', return_value=native):
            with self.assertRaisesRegex(ValueError, 'Coverage scanner differs'):
                self.gate(good, edges)
        collector = self.root / 'collector.txt'
        collector.write_bytes(c.INTERNAL_COLLECTOR.read_bytes() + b'\n// changed collector bytes\n')
        with patch.object(c, 'INTERNAL_COLLECTOR', collector):
            with self.assertRaisesRegex(ValueError, 'Coverage scanner differs'):
                self.gate(good, edges)
        (self.root / 'calls.php').write_text('<?php namespace Drift; function strlen($x){} strlen("x");')
        with self.assertRaises(ValueError):
            self.gate(good, edges)

    def test_direct_verifier_rejects_forged_native_functions_constants_classes_and_aliases(self):
        native = c.internal_symbols(php=self.php, scratch=SCRATCH)
        for source, kind, invented, resolution in [
                ('<?php \\missing_native();', 'functions', 'missing_native', 'internal'),
                ('<?php \\MISSING_NATIVE;', 'constants', 'MISSING_NATIVE', 'internal'),
                ('<?php new \\MissingNative;', 'classes', 'MissingNative', 'internal'),
                ('<?php new \\AliasNative;', 'classes', 'MissingNative', 'alias')]:
            cov, symbols = self.analyze(source)
            good, edges = self.classify(cov, symbols)
            key = next(iter(edges))
            good['classifications'][key]['resolution'] = resolution
            if resolution == 'alias':
                edges[key]['target'] = invented
            forged = copy.deepcopy(native)
            forged[kind].append(invented)
            with self.assertRaisesRegex(ValueError, 'Supplied internal inventory differs'):
                c.verify_coverage(self.root, good, edges, {}, forged, php=self.php, scratch=SCRATCH,
                    process_composition={'process': {'aliases': {'AliasNative': invented}}})
        for source in ['<?php \\MissingAlias();', '<?php \\MissingAlias;']:
            cov, symbols = self.analyze(source)
            good, edges = self.classify(cov, symbols)
            key = next(iter(edges))
            good['classifications'][key]['resolution'] = 'alias'
            edges[key]['target'] = 'stdClass'
            with self.assertRaisesRegex(ValueError, 'Class alias cannot resolve'):
                c.verify_coverage(self.root, good, edges, {}, native, php=self.php, scratch=SCRATCH,
                    process_composition={'process': {'aliases': {'MissingAlias': 'stdClass'}}})

    def test_source_metadata_hash_spans_and_zero_symbol_file(self):
        source = '<?php namespace Meta; function local(){} const VALUE=1; local(); VALUE; file_put_contents(__DIR__."/EXECUTED", "x");'
        cov, symbols = self.analyze(source, {'empty.php': '<?php // no symbol declarations'})
        self.assertEqual(set(symbols['php_files']), {'calls.php', 'empty.php'})
        entry = symbols['functions']['meta\\local'][0]
        self.assertEqual(source[slice(*entry['byte_span'])], 'function local(){}')
        self.assertEqual(entry['sha256'], cov['php_files']['calls.php']['sha256'])
        self.assertFalse((self.root / 'EXECUTED').exists())

    def test_schema_source_enum_is_narrow(self):
        schema = json.loads((ROOT / 'scripts/hybrid/source-coverage.schema.json').read_bytes())
        cov, symbols = self.analyze('<?php namespace Valid; function local(){} local();')
        good, edges = self.classify(cov, symbols)
        jsonschema.validate(good, schema)
        key = next(k for k, value in good['classifications'].items() if value['resolution'] == 'source')
        for mutation in [{'resolution': 'potential_source'}, {'availability': 'guaranteed'}]:
            invalid = copy.deepcopy(good)
            invalid['classifications'][key].update(mutation)
            with self.assertRaises(jsonschema.ValidationError):
                jsonschema.validate(invalid, schema)
        cov, symbols = self.analyze('<?php namespace Bad; \\Unknown\\missing();')
        with self.assertRaisesRegex(ValueError, 'Unproven source symbol availability'):
            self.gate(*self.classify(cov, symbols, forge=True))


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--php', default='php')
    parser.add_argument('--scratch-root')
    args, rest = parser.parse_known_args()
    SymbolTests.php = args.php
    if args.scratch_root:
        SCRATCH = ROOT / args.scratch_root
        c.SCRATCH_ROOT = SCRATCH
    unittest.main(argv=[__file__, *rest])

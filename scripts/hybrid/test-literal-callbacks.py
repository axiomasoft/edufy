#!/usr/bin/env python3
"""Exact literal callback challenges; offline source inventory, no product boot."""
import argparse
import copy
import json
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch

from artifacts import ROOT, source_coverage_api, target_php

c = source_coverage_api()
SCRATCH = ROOT / 'storage/hybrid/source-coverage/literal-callbacks/tests'


class CallbackTests(unittest.TestCase):
    php = 'php'

    def setUp(self):
        SCRATCH.mkdir(parents=True, exist_ok=True)
        self.temp = tempfile.TemporaryDirectory(prefix='callbacks-', dir=SCRATCH)
        self.root = Path(self.temp.name)
        self.addCleanup(self.temp.cleanup)

    def analyze(self, source, extra=None):
        (self.root / 'calls.php').write_text(source)
        for path, text in (extra or {}).items():
            (self.root / path).write_text(text)
        return c._analysis(self.root, php=self.php, scratch=SCRATCH)

    def classify(self, coverage, symbols):
        data, edges = copy.deepcopy(coverage), {}
        companions = {x['string_site_id'] for x in symbols['callbacks'].values() if x['string_site_id'] is not None}
        for site_id, site in data['sites'].items():
            kind = site['token_kind']
            if kind in c.NONLOADING:
                data['classifications'][site_id] = {'load_stage': 'declaration', 'resolution': 'nonloading',
                    'nonloading_reason': c.NONLOADING[kind]}
                continue
            lookup = symbols['lookups'].get(site_id, {})
            resolution = 'source' if lookup.get('status') in {'same_file_function', 'same_file_prior_const'} else 'internal'
            stage = 'declaration' if kind.startswith('declaration_') else 'active_resolution'
            target = lookup.get('selected') if site_id in companions else site['resolved_target']
            data['classifications'][site_id] = {'load_stage': stage, 'resolution': resolution, 'edge_id': site_id}
            edges[site_id] = {'source': {'path': site['path'], 'sha256': data['php_files'][site['path']]['sha256']},
                'target': target, 'load_stage': stage}
        return data, edges

    def gate(self, coverage, edges):
        composition = {'profiles': {'fixture': {'processes': {'http': {'records': [], 'aliases': {}}}}}, 'records': {}}
        return c.verify_staged_gate(self.root, coverage, edges, composition, 'fixture', {'classmap': {}}, {},
            php=self.php, scratch=SCRATCH)

    def reject(self, coverage, symbols):
        with self.assertRaises(ValueError):
            self.gate(*self.classify(coverage, symbols))

    def test_native_both_dispatchers_and_exact_case_companion(self):
        cov, symbols = self.analyze(r"""<?php namespace NativeCalls;
            use function call_user_func as invoke;
            invoke('StRlEn', 'abc'); \call_user_func_array('\StRlEn', ['abc']);
        """)
        self.assertEqual(len(symbols['callbacks']), 2)
        self.assertEqual({x['dispatcher'] for x in symbols['callbacks'].values()}, {'call_user_func', 'call_user_func_array'})
        for site_id, callback in symbols['callbacks'].items():
            self.assertEqual(callback['disposition'], 'literal_function_lookup')
            self.assertEqual(symbols['lookups'][site_id]['selected'], 'strlen')
            self.assertEqual(symbols['lookups'][site_id]['candidates'], [callback['spelling'].removeprefix('\\')])
        companion = next(x['string_site_id'] for x in symbols['callbacks'].values() if x['string_site_id'])
        self.assertEqual(cov['sites'][companion]['resolved_target'], 'StRlEn')
        self.assertEqual(self.gate(*self.classify(cov, symbols))['status'], 'staged_source_verified')

    def test_source_forward_function_available_for_both_dispatchers(self):
        cov, symbols = self.analyze(r"""<?php namespace SourceCalls;
            call_user_func('SourceCalls\local'); call_user_func_array('\SourceCalls\LOCAL', []);
            function local() { return 1; }
        """)
        self.assertEqual({symbols['lookups'][key]['status'] for key in symbols['callbacks']}, {'same_file_function'})
        self.assertEqual(self.gate(*self.classify(cov, symbols))['status'], 'staged_source_verified')
        self.assertEqual({x['availability'] for x in symbols['functions']['sourcecalls\\local']}, {'file_compile_function'})

    def test_conditional_nested_other_file_duplicate_remain_pending(self):
        cases = [
            (r"<?php if (false) { function target(){} } call_user_func('target');", None),
            (r"<?php function outer(){ function target(){} } call_user_func('target');", None),
            ("<?php call_user_func('target');", {'other.php': '<?php function target(){}'}),
            (r"<?php function target(){} call_user_func('target');", {'other.php': '<?php function target(){}'}),
        ]
        for source, extra in cases:
            with self.subTest(source=source, extra=extra):
                for path in self.root.glob('*.php'):
                    path.unlink()
                cov, symbols = self.analyze(source, extra)
                self.assertEqual({x['disposition'] for x in symbols['callbacks'].values()}, {'pending_runtime_callback'})
                self.reject(cov, symbols)
                good, edges = self.classify(cov, symbols)
                for key in symbols['callbacks']:
                    good['classifications'][key]['resolution'] = 'source'
                with self.assertRaises(ValueError):
                    self.gate(good, edges)

    def test_callback_string_ignores_imports_namespace_and_dispatcher_shadow(self):
        for source in [
            r"<?php namespace Import; use function strlen as alias; call_user_func('alias','x');",
            r"<?php namespace Local; function target(){} call_user_func('target');",
            r"<?php namespace Shadow; if(false){function call_user_func(){}} call_user_func('strlen','x');",
            r"<?php namespace Shadow; function call_user_func(){} call_user_func('strlen','x');",
        ]:
            with self.subTest(source=source):
                cov, symbols = self.analyze(source)
                self.reject(cov, symbols)
                self.assertEqual({x['disposition'] for x in symbols['callbacks'].values()}, {'pending_runtime_callback'})

    def test_unknown_methods_closures_named_unpack_first_class_and_dynamic_dispatcher(self):
        for source in [
            "<?php call_user_func($unknown);",
            "<?php call_user_func(['MissingClass','method']);",
            "<?php call_user_func('MissingClass::method');",
            "<?php call_user_func(function(){});",
            "<?php call_user_func(callback:'strlen',string:'abc');",
            "<?php call_user_func(...$arguments);",
            "<?php call_user_func('strlen', ...$arguments);",
            "<?php call_user_func('strlen', string:'abc');",
            "<?php call_user_func(...);",
            "<?php forward_static_call('strlen','abc');",
            "<?php ('call_user_func')('strlen','abc');",
            r"<?php ('\call_user_func_array')('strlen',['abc']);",
        ]:
            with self.subTest(source=source):
                cov, symbols = self.analyze(source)
                self.assertTrue(any(x['mechanism'] == 'runtime_callback' for x in symbols['runtime_producers']))
                self.reject(cov, symbols)

    def test_forwarded_symbol_producers_never_disappear(self):
        for target in ['define', 'call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array']:
            with self.subTest(target=target):
                cov, symbols = self.analyze("<?php call_user_func('" + target + "', $value);")
                self.assertEqual({x['disposition'] for x in symbols['callbacks'].values()}, {'pending_runtime_callback'})
                self.reject(cov, symbols)

    def test_exact_invalid_string_spelling_rejects(self):
        for literal in ["''", r"'\\\\strlen'", "' strlen'", "'strlen '", r'"strlen\0"', "'namespace\\\\strlen'", "'strlen::method'"]:
            with self.subTest(literal=literal):
                cov, symbols = self.analyze("<?php call_user_func(" + literal + ",'abc');")
                self.reject(cov, symbols)

    def test_exact_related_sites_classifications_and_edges_required(self):
        cov, symbols = self.analyze(r"<?php call_user_func('\strlen','abc');")
        good, edges = self.classify(cov, symbols)
        callback = next(iter(symbols['callbacks'].values()))
        related = [callback['callback_site_id'], callback['dispatcher_site_id'], callback['string_site_id']]
        for site_id in related:
            for what in ['site', 'classification', 'edge', 'target', 'span', 'hash']:
                with self.subTest(site_id=site_id, what=what):
                    mutant, mutated_edges = copy.deepcopy(good), copy.deepcopy(edges)
                    if what == 'site':
                        del mutant['sites'][site_id]
                    elif what == 'classification':
                        del mutant['classifications'][site_id]
                    elif what == 'edge':
                        del mutated_edges[site_id]
                    elif what == 'target':
                        mutated_edges[site_id]['target'] = 'trim'
                    elif what == 'span':
                        mutant['sites'][site_id]['byte_span'][0] += 1
                    else:
                        mutated_edges[site_id]['source']['sha256'] = '0' * 64
                    with self.assertRaises(ValueError):
                        self.gate(mutant, mutated_edges)

    def test_alias_classmap_nonloading_and_inert_cannot_hide_callbacks(self):
        cov, symbols = self.analyze(r"<?php function body(){call_user_func('\strlen','abc');}")
        good, edges = self.classify(cov, symbols)
        callback = next(iter(symbols['callbacks'].values()))
        for site_id in [callback['callback_site_id'], callback['dispatcher_site_id'], callback['string_site_id']]:
            for resolution in ['alias', 'classmap', 'nonloading']:
                with self.subTest(site_id=site_id, resolution=resolution):
                    mutant = copy.deepcopy(good)
                    mutant['classifications'][site_id]['resolution'] = resolution
                    with self.assertRaises(ValueError):
                        self.gate(mutant, edges)
            mutant = copy.deepcopy(good)
            mutant['classifications'][site_id]['load_stage'] = 'inert_body'
            with self.assertRaises(ValueError):
                self.gate(mutant, edges)

    def test_fresh_native_source_callback_and_helper_identity_reject_drift(self):
        cov, symbols = self.analyze("<?php call_user_func('strlen','abc');")
        good, edges = self.classify(cov, symbols)
        for tool in ['SCANNER', 'SYMBOL_HELPER', 'INTERNAL_COLLECTOR']:
            with self.subTest(tool=tool):
                path = self.root.parent / (self.root.name + '-' + tool + '.php')
                path.write_bytes(getattr(c, tool).read_bytes() + b'\n// changed bytes\n')
                try:
                    with patch.object(c, tool, path), self.assertRaises(ValueError):
                        self.gate(good, edges)
                finally:
                    path.unlink()
        native = c.internal_symbols(php=self.php, scratch=SCRATCH)
        forged = copy.deepcopy(native)
        forged['functions'].append('invented_callback')
        with self.assertRaisesRegex(ValueError, 'fresh native'):
            c.verify_coverage(self.root, good, edges, {}, forged, php=self.php, scratch=SCRATCH)
        (self.root / 'calls.php').write_text("<?php call_user_func('trim','abc');")
        with self.assertRaises(ValueError):
            self.gate(good, edges)

    def test_unavailable_callback_has_zero_body_effects_in_actual_php(self):
        cov, symbols = self.analyze(r"""<?php $effects=0;
            if(false){function unavailable(){ $GLOBALS['effects']++; }}
            try {call_user_func('unavailable');} catch (\Throwable $error) {
                echo json_encode(['exception'=>$error::class,'effects'=>$effects]);
            }
        """)
        self.reject(cov, symbols)
        result = target_php([str(self.root / 'calls.php')], SCRATCH) if self.php == 'target' else subprocess.run(
            [self.php, str(self.root / 'calls.php')], text=True, capture_output=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(json.loads(result.stdout), {'exception': 'TypeError', 'effects': 0})

    def test_target_capture_rejects_hash_length_fields_missing_and_symlink(self):
        if self.php != 'target':
            self.skipTest('Actual target capture transport only')
        real_target = c.target_php
        for mutation in ['hash', 'length', 'type', 'fields', 'missing', 'symlink', 'exit']:
            with self.subTest(mutation=mutation):
                def mutate(command, writable_root, *args, **kwargs):
                    result = real_target(command, writable_root, *args, **kwargs)
                    if command[0] != '-r':
                        return result
                    value = json.loads(result.stdout)
                    if mutation == 'hash':
                        value['sha256'] = '0' * 64
                    elif mutation == 'length':
                        value['bytes'] += 1
                    elif mutation == 'type':
                        value['bytes'] = True
                    elif mutation == 'fields':
                        value['accepted'] = True
                    elif mutation in {'missing', 'symlink'}:
                        output = Path(command[-2])
                        if mutation == 'symlink':
                            alternate = output.with_name('alternate.json')
                            output.rename(alternate)
                            output.symlink_to(alternate.name)
                        else:
                            output.unlink()
                    else:
                        result.returncode = 1
                    result.stdout = json.dumps(value)
                    return result
                with patch.object(c, 'target_php', side_effect=mutate), self.assertRaises(ValueError):
                    self.analyze("<?php call_user_func('strlen','abc');")

    def test_target_nonascii_large_site_exact_replay_and_ids(self):
        if self.php != 'target':
            self.skipTest('Actual target UTF8 capture transport only')
        literal = '뷰' * 100000 + '\\tail'
        cov, symbols = self.analyze("<?php '" + literal + "'; call_user_func('strlen','abc');")
        string = next(site for site in cov['sites'].values() if site['token_kind'] == 'string_target')
        self.assertEqual(string['resolved_target'], literal)
        self.assertTrue(all(c.digest(c.canonical(site)) == site_id for site_id, site in cov['sites'].items()))
        repeated, repeated_symbols = c._analysis(self.root, php=self.php, scratch=SCRATCH)
        self.assertEqual(cov, repeated)
        self.assertEqual(symbols, repeated_symbols)


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--php', default='php')
    parser.add_argument('--scratch-root')
    args, rest = parser.parse_known_args()
    CallbackTests.php = args.php
    if args.scratch_root:
        SCRATCH = ROOT / args.scratch_root
    c.SCRATCH_ROOT = SCRATCH
    unittest.main(argv=[__file__, *rest])

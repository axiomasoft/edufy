#!/usr/bin/env python3
"""Meaningful finite source tests. Synthetic PHP never represents product acceptance."""
import argparse
import copy
import importlib.util
import json
from pathlib import Path
import shutil
import sys
import tempfile
import unittest
from unittest.mock import patch

from artifacts import ROOT, canonical, digest, target_php
import artifacts
import composition

spec = importlib.util.spec_from_file_location('source_coverage_di_tests', ROOT / 'scripts/hybrid/source-coverage.py')
c = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = c
spec.loader.exec_module(c)
di = c.source_di
SCRATCH = ROOT / 'storage/hybrid/contextual-di-executable-expression-fix-tests-20261009'
EVIDENCE = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/contextual-di-executable-expression-fix'


def record_target(command, writable_root, *args, **kwargs):
    request_inputs = [Path(arg) for arg in command if isinstance(arg, str) and arg.endswith('/request.json') and Path(arg).is_relative_to(writable_root)]
    kwargs['readonly_inputs'] = [*kwargs.get('readonly_inputs', []), *request_inputs]
    result = target_php(command, writable_root, *args, **kwargs)
    invocation = Path(result.args[result.args.index('-f') + 1]).parent
    destination = EVIDENCE / 'target-invocations' / invocation.name
    destination.mkdir(parents=True, exist_ok=True)
    for name in ('compose.json','rendered-config.json','commands.json','image-inspect.json','before-inspect.json','after-inspect.json','execution.json','cleanup.json','cleanup.log','absence.log'):
        shutil.copyfile(invocation / name, destination / name)
    cleanup = json.loads((destination / 'cleanup.json').read_text())
    inspection = json.loads((destination / 'before-inspect.json').read_text())[0]
    assert cleanup['absent'] and cleanup['compose_down_exit'] == 0
    assert inspection['HostConfig']['NetworkMode'] == 'none'
    assert inspection['HostConfig']['ReadonlyRootfs'] is True
    assert not inspection['HostConfig']['PortBindings']
    assert all(mount['RW'] is False for mount in inspection['Mounts'] if mount['Destination'] == '/app')
    return result


class SourceDITests(unittest.TestCase):
    php = 'php'

    @classmethod
    def setUpClass(cls):
        SCRATCH.mkdir(parents=True, exist_ok=True)
        cls.temp = tempfile.TemporaryDirectory(prefix='di-fixtures-', dir=SCRATCH)
        cls.root = Path(cls.temp.name)
        cls.source = cls.root / 'fixture.php'
        cls.source.write_text('''<?php namespace SourceDIFixture;
            use Illuminate\\Container\\BoundMethod as Imported;
            use Foreign\\Group\\{Helper as Alias};
            #[\\SensitiveParameter] class Local {
                #[\\Override] public string $field;
                public function __construct(#[\\SensitiveParameter] public string $name = 'default') {}
                #[\\Override] public static function member() {}
            }
            function raw($app) { Imported::call($app, 'nothing'); }
            function reflect($app) { Imported::getCallReflector('nothing'); }
            function first() { return Local::member(...); }
            function arrayCallable() { return [Local::class, 'member']; }
            function unknown($class, $method, $object) { $class::$method(); Local::$method(); $object->$method(); return call_user_func([$class, $method]); }
            function field($class) { return $class::$field; }
            function dispatch($callback) { return forward_static_call($callback); }
            function register($app, $capture) { $app->singleton('synthetic.value', function ($app) use ($capture) { return $capture; }); }
            throw new \\RuntimeException('Fixtures must never execute');
        ''')
        cls.analysis, cls.symbols, cls.native = c._analysis(cls.root, php=cls.php, scratch=SCRATCH, _include_native=True)
        cls.recipes = json.loads((ROOT / di.RECIPE_PATH).read_text())
        cls.documents, cls.report = composition.compile_structure_inputs(strict=False)

    @classmethod
    def tearDownClass(cls):
        cls.temp.cleanup()

    def test_exact_six_maps_and_member_join(self):
        audit = di.validate_audit(self.analysis)
        self.assertEqual(set(audit), {'schema_version', 'files', 'members', 'registrations', 'attributes', 'guard_bridges'})
        self.assertEqual(audit['files'], {'fixture.php': digest(self.source.read_bytes())})
        bound = [row for row in audit['members'].values() if row['static_class'] == 'Illuminate\\Container\\BoundMethod']
        self.assertEqual({row['member'] for row in bound}, {'call', 'getCallReflector'})
        for row in bound:
            self.assertTrue(row['site_ids'])
            self.assertIn(b'Imported::', self.source.read_bytes()[slice(*row['call_span'])])

    def test_callable_dynamic_field_and_parameter_attributes_are_not_omitted(self):
        rows = list(self.analysis['di']['members'].values())
        self.assertGreaterEqual(sum(row['dispatch'] == 'static_callable' for row in rows), 3)
        self.assertGreaterEqual(sum(row['dispatch'] == 'dynamic_static' for row in rows), 4)
        self.assertTrue(any(row['dispatch'] == 'instance_di' and row['member'] is None for row in rows))
        attrs = list(self.analysis['di']['attributes'].values())
        self.assertEqual({row['scope'] for row in attrs}, {'class', 'method', 'property', 'parameter'})
        self.assertEqual(next(row for row in attrs if row['scope'] == 'parameter')['parameter'], 'name')

    def test_php_case_identity_and_literal_data_use(self):
        with tempfile.TemporaryDirectory(prefix='case-data-', dir=SCRATCH) as directory:
            root = Path(directory)
            entry = root / 'entry.php'
            for spelling in ('call', 'CALL', 'CaLl'):
                entry.write_text("<?php function caseEntry($app) { \\iLLuminate\\Container\\bOUNDmETHOD::" + spelling + "($app, 'strlen'); $app->SiNgLeToN('example', Example::class); }")
                fresh, _, native = c._analysis(root, php=self.php, scratch=SCRATCH, _include_native=True)
                self.assertTrue(any(row['dispatch'] == 'instance_di' and row['member'] == 'SiNgLeToN' for row in fresh['di']['members'].values()))
                self.assertEqual(next(iter(fresh['di']['registrations'].values()))['api'], 'singleton')
                with self.assertRaisesRegex(ValueError, 'runtime/role/canonical'):
                    di.verify_di_admission(root, fresh, None, {'schema_version': 1, 'recipes': []}, _context=c._mint_context(root, fresh, native, None, None, None))
            entry.write_text("<?php function literalData($object) { foreach (['blade', 'php'] as $engine) {} return ['concrete', 'shared'] === ['target_source', 'registration_source'] && 'Example::hidden' === 'Example::hidden' && $object::class; }")
            fresh, _, native = c._analysis(root, php=self.php, scratch=SCRATCH, _include_native=True)
            self.assertFalse(fresh['di']['members'])
            self.assertEqual(di.verify_di_admission(root, fresh, None, {'schema_version': 1, 'recipes': []}, _context=c._mint_context(root, fresh, native, None, None, None))['status'], 'di_source_verified')

    def test_executable_expression_targets_require_finite_public_static_proof(self):
        prefix = '<?php namespace ExpressionFixture; class Subject { public static function Allowed() {} private static function Hidden() {} } '
        cases = {
            'numbered_private': ("function run() { return ([0 => Subject::class, 1 => 'Hidden'])(); }", False, False),
            'coalesce_private': ("function run() { return ([Subject::class,'Hidden'] ?? [Subject::class,'Allowed'])(); }", False, False),
            'mixed_unknown': ("function run($condition,$callback) { return ($condition ? ([Subject::class,'Allowed'] ?? $callback) : [Subject::class,'Allowed'])(); }", False, True),
            'unknown_invocations': ("function run($callback,$object,$key) { $callback(); ($object->callback)(); ($object[$key])(); }", False, True),
            'public_controls': ("function run($condition) { ([1 => 'aLLoWeD', 0 => Subject::class])(); (['0' => Subject::class, 'Allowed'])(); ([Subject::class,'Allowed'] ?? 'ExpressionFixture\\\\Subject::Allowed')(); ($condition ? Subject::Allowed(...) : [Subject::class,'Allowed'])(); array_filter(array: [], callback: [1 => 'Allowed', 0 => Subject::class]); }", True, False),
            'ordinary_data': ("function run($object) { foreach ([0 => 'blade', 1 => 'php'] as $value) {} $aliases = ['Alias' => Subject::class, 'Other' => Subject::class]; return ['concrete','shared'] === ['target_source','registration_source'] && 'ExpressionFixture\\\\Subject::Hidden' === 'ExpressionFixture\\\\Subject::Hidden' && $object::class; }", True, False),
        }
        for name, (body, public, unresolved) in cases.items():
            with self.subTest(name=name), tempfile.TemporaryDirectory(prefix=name+'-', dir=SCRATCH) as directory:
                root = Path(directory); (root/'entry.php').write_text(prefix+body)
                fresh, _, native = c._analysis(root, php=self.php, scratch=SCRATCH, _include_native=True)
                rows = list(fresh['di']['members'].values())
                if name == 'ordinary_data':
                    self.assertFalse(rows)
                    self.assertEqual(di.verify_di_admission(root, fresh, None, {'schema_version':1,'recipes':[]}, _context=c._mint_context(root,fresh,native,None,None,None))['protected_sites'], 0)
                    continue
                self.assertTrue(rows)
                self.assertEqual(any(row['dispatch']=='dynamic_static' for row in rows), unresolved)
                if public:
                    self.assertGreaterEqual(len(rows), 7)
                    for row in rows:
                        self.assertEqual(row['dispatch'], 'static_callable')
                        di._verify_static_callable(root, fresh, row)
                else:
                    with self.assertRaisesRegex(ValueError, 'DI runtime/role/canonical'):
                        di.verify_di_admission(root, fresh, None, {'schema_version':1,'recipes':[]}, _context=c._mint_context(root,fresh,native,None,None,None))
                    if not unresolved:
                        private = next(row for row in rows if row['member']=='Hidden')
                        with self.assertRaisesRegex(ValueError, 'exact public static declaration'):
                            di._verify_static_callable(root, fresh, private)

    def test_complete_registration_closure_parameters_and_captures(self):
        row = next(iter(self.analysis['di']['registrations'].values()))
        witness = row['closure_witness']
        self.assertEqual(set(witness), {'byte_span','start_line','end_line','ast_sha256','parameters','captures','enclosing_symbol'})
        self.assertEqual(witness['parameters'][0]['name'], 'app')
        self.assertEqual(witness['captures'], [{'name': 'capture', 'by_reference': False}])
        self.assertEqual(row['receiver'], '$app')
        self.assertEqual(row['enclosing_symbol'], 'SourceDIFixture\\register')

    def test_member_omission_substitution_self_rehash_and_closed_keys(self):
        for mutate in (lambda a: a['di']['members'].pop(next(iter(a['di']['members']))),
                       lambda a: next(iter(a['di']['members'].values())).update(member='getCallReflector'),
                       lambda a: a['di'].update(accepted=True),
                       lambda a: a['di']['files'].clear()):
            bad = copy.deepcopy(self.analysis)
            mutate(bad)
            context = c._mint_context(self.root, self.analysis, self.native, None, None, None)
            with self.assertRaises(ValueError):
                di.verify_di_admission(self.root, bad, None, {'schema_version':1,'recipes':[]}, _context=context)
        # Complete-site self rehash does not create fresh scanner authority.
        bad = copy.deepcopy(self.analysis)
        key, row = next(iter(bad['di']['members'].items()))
        del bad['di']['members'][key]
        row['member'] = 'safe'
        bad['di']['members'][digest(canonical(row))] = row
        with self.assertRaisesRegex(ValueError, 'context identity'):
            di.verify_di_admission(self.root, bad, None, {'schema_version':1,'recipes':[]}, _context=c._mint_context(self.root,self.analysis,self.native,None,None,None))

    def test_direct_consumer_requires_canonical_context_before_classmap_or_proof(self):
        coverage = copy.deepcopy(self.analysis)
        coverage['classifications'] = {key: {} for key in coverage['sites']}
        with self.assertRaisesRegex(ValueError, 'DI runtime/role/canonical'):
            c.verify_coverage(self.root, coverage, {}, {}, self.native, php=self.php, proof_executor=lambda *args: self.fail('Proof must not execute'))

    def test_untrusted_partial_and_cached_tuple_is_rejected(self):
        for kwargs in ({'_verified_scan':self.analysis},
                       {'_verified_scan':self.analysis,'_verified_symbols':self.symbols,'_verified_native':self.native},
                       {'_verified_scan':self.analysis,'_verified_symbols':self.symbols,'_verified_native':self.native,'_verified_di':self.analysis['di'],'_scan_authority':c._SCANNED_SUBJECT}):
            with self.assertRaisesRegex(ValueError, 'Untrusted supplied staged'):
                c.verify_coverage(self.root,self.analysis,{}, {},self.native,php=self.php,**kwargs)

    def test_actual_eighteen_recipes_complete_ast_relay_and_replacements(self):
        _, actual, _ = composition._di_inputs(ROOT, {})
        di.validate_recipes(self.recipes, actual)
        self.assertEqual(len(self.recipes['recipes']),18)
        self.assertEqual(sum(row['replaces'] is not None for row in self.recipes['recipes']),2)
        for row in self.recipes['recipes']:
            if row['api'] != 'bind' or row['concrete_kind'] == 'class':
                self.assertTrue(row['relay_sites'])
            if row['closure_witness']:
                self.assertIn('parameters',row['closure_witness'])
                self.assertIn('captures',row['closure_witness'])
        for mutate in (lambda r:r['recipes'].pop(), lambda r:r['recipes'][0].update(provider='owner.namespace'),
                       lambda r:r['recipes'][0]['source'].update(sha256='0'*64),
                       lambda r:r['recipes'][0].update(relay_sites=[]),
                       lambda r:r['recipes'][1]['closure_witness'].update(captures=[{'name':'forged','by_reference':False}])):
            bad=copy.deepcopy(self.recipes);mutate(bad)
            with self.assertRaises(ValueError):di.validate_recipes(bad,actual)

    def test_every_actual_role_has_fresh_distinct_context_and_cold_cached_join(self):
        _, actual, _ = composition._di_inputs(ROOT,{})
        roles = self.documents['composition']['profiles']['community']['processes']
        self.assertEqual(set(roles), {'http','console','worker','scheduler','realtime'})
        actual=copy.deepcopy(actual);actual['scanner']=c.scanner_identity({})
        contexts=[]
        for role,process in roles.items():
            selected={'runtime':'community','role':role,'process':process,'records':{key:self.documents['composition']['records'][key] for key in process['records']}}
            policy=di.derive_role_policy(actual,selected,self.recipes)
            self.assertEqual(process['di_admission']['policy_sha256'],digest(canonical(policy)))
            cold=digest(canonical({'process':process,'records':selected['records']}))
            cached=digest(canonical(json.loads(canonical({'process':process,'records':selected['records']}))))
            self.assertEqual(cold,cached)
            context=c._mint_context(self.root,self.analysis,self.native,selected,'community',role)
            contexts.append(context)
            altered=copy.deepcopy(selected);altered['role']='foreign'
            self.assertNotEqual(context.selected_sha256,digest(canonical(altered)))
        self.assertEqual(len({id(context) for context in contexts}),5)
        self.assertEqual(len({context.selected_sha256 for context in contexts}),5)

    def test_repo_draft_audit_cannot_stand_in_for_staged_generated_php(self):
        _,actual,_=composition._di_inputs(ROOT,{})
        generated=self.root/'vendor/composer/autoload_classmap.php'
        generated.parent.mkdir(parents=True);generated.write_text('<?php return [];')
        try:
            context=c._mint_context(self.root,self.analysis,self.native,None,None,None)
            with self.assertRaisesRegex(ValueError,'fresh complete source inventory'):
                di.verify_di_admission(self.root,actual,None,self.recipes,_context=context)
        finally:generated.unlink()

    def test_three_consumer_apis_reject_raw_static_on_every_actual_role(self):
        # Actual source bytes and actual canonical roles; the additional raw call
        # is an explicit negative fixture. No successful product acceptance is minted.
        with tempfile.TemporaryDirectory(prefix='role-negative-',dir=SCRATCH) as directory:
            root=Path(directory)
            canon=self.documents['composition']
            role_map=canon['profiles']['community']['processes']
            ids={key for process in role_map.values() for key in process['records']}
            records={key:canon['records'][key] for key in ids}
            paths=set(di._GUARD_SOURCE_HASHES)|{row['source']['path'] for row in self.recipes['recipes']}
            paths|={row['source']['path'] for row in records.values()}
            paths|={callback['path'] for row in records.values() for callback in row.get('callbacks',{}).values() if callback is not None}
            for path in paths:
                target=root/path;target.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/path,target)
            target=root/di.RECIPE_PATH;target.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/di.RECIPE_PATH,target)
            (root/'raw-negative.php').write_text("<?php use Illuminate\\Container\\BoundMethod as Raw; function rawNegative($app) { Raw::call($app, 'strlen'); }")
            analysis,symbols,native=c._analysis(root,php=self.php,scratch=SCRATCH,_include_native=True)
            coverage=copy.deepcopy(analysis);coverage['classifications']={key:{} for key in coverage['sites']}
            audit_file=root/di.AUDIT_PATH;audit_file.parent.mkdir(parents=True,exist_ok=True);audit_file.write_bytes(di.audit_bytes(analysis['di']))
            compiled=composition.compile_structure_inputs(strict=False,di_subject=(root,analysis,'community'))[0]['composition']
            classmap={row['target']:row['source']['path'] for row in records.values() if row['kind']=='provider'}
            called=[]
            original=di.verify_di_admission
            def consume(*args,**kwargs):
                called.append(kwargs['_context'].role)
                return original(*args,**kwargs)
            with patch.object(di,'verify_di_admission',side_effect=consume):
                for role,process in compiled['profiles']['community']['processes'].items():
                    selected={'process':process,'records':{key:records[key] for key in process['records']}}
                    canonical_selected={'runtime':'community','role':role,**selected}
                    for mode in ('direct','staged','reused'):
                        with self.subTest(role=role,mode=mode):
                            with self.assertRaisesRegex(ValueError,'Raw BoundMethod::call unavailable'):
                                if mode=='staged':
                                    staged={'profiles':{'community':{'modules':canon['profiles']['community']['modules'],'processes':{role:process}}},'records':records}
                                    c.verify_staged_gate(root,coverage,{},staged,'community',{'classmap':classmap},{},php=self.php,scratch=SCRATCH)
                                else:
                                    kwargs={} if mode=='direct' else {'_verified_scan':analysis,'_verified_symbols':symbols,'_verified_native':native,'_verified_di':analysis['di'],'_di_context':c._mint_context(root,analysis,native,canonical_selected,'community',role),'_scan_authority':c._SCANNED_SUBJECT}
                                    c.verify_coverage(root,coverage,{},classmap,native,php=self.php,runtime='community',role=role,process_composition=selected,scratch=SCRATCH,proof_executor=lambda *args:self.fail('Raw static path must precede proof'),**kwargs)
            self.assertEqual(len(called),15)
            self.assertEqual({role:called.count(role) for role in role_map},{role:3 for role in role_map})
            (EVIDENCE/'three-consumer-actual-role-negatives.json').write_text(json.dumps({'runtime':'community','roles':list(role_map),'consumer_calls':called,'outcome':'all15 rejected raw static before proof; no product source acceptance'},indent=2)+'\n')

    def test_finite_field_metadata_joins_actual_declaration_and_hash(self):
        with tempfile.TemporaryDirectory(prefix='field-metadata-',dir=SCRATCH) as directory:
            root=Path(directory)
            for path in di.FIELD_METADATA.values():
                destination=root/path;destination.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/path,destination)
            (root/'field.php').write_text("<?php #[\\Illuminate\\Database\\Eloquent\\Attributes\\Table('literal')] #[\\Platform\\Contracts\\PersonalData('owner_id')] class FieldMetadataFixture {}")
            analysis,_,_=c._analysis(root,php=self.php,scratch=SCRATCH,_include_native=True)
            rows=[row for row in analysis['di']['attributes'].values() if row['path']=='field.php']
            self.assertEqual(len(rows),2)
            for row in rows:
                di._verify_attribute(root,analysis,row)
                for changes in ({'identity':'Unknown\\Attribute'}, {'scope':'parameter'}, {'scope':'property'}):
                    broken=dict(row,**changes)
                    with self.assertRaisesRegex(ValueError,'Unknown/contextual'):
                        di._verify_attribute(root,analysis,broken)
            broken=copy.deepcopy(analysis)
            broken['di']['files'][di.FIELD_METADATA[rows[0]['identity']]]='0'*64
            with self.assertRaisesRegex(ValueError,'exact source witness'):
                di._verify_attribute(root,broken,rows[0])

    def test_controlled_container_bridge_joins_exact_call_and_guard_implementation(self):
        _,actual,_=composition._di_inputs(ROOT,{})
        bridges=list(actual['di']['guard_bridges'].values())
        self.assertEqual(len(bridges),2)
        call=next(row for row in bridges if row['callee']['symbol']=='Illuminate\\Container\\Container::call')
        di._verify_guards(ROOT,actual['di'],call)
        member=actual['di']['members'][call['static_site_id']]
        self.assertEqual(member['static_class'],'Illuminate\\Container\\BoundMethod')
        self.assertEqual(member['member'],'call')
        build=next(row for row in bridges if row['callee']['symbol']=='Illuminate\\Container\\Container::resolve')
        self.assertEqual((ROOT/build['callee']['path']).read_bytes()[slice(*build['callee']['byte_span'])],b'$this->build($concrete)')
        broken=copy.deepcopy(actual['di']);broken['files']['app/Runtime/RuntimeApplication.php']='0'*64
        with self.assertRaisesRegex(ValueError,'implementation/source'):
            di._verify_guards(ROOT,broken,call)

    def test_caller_forged_analysis_or_context_cannot_mint_fresh_authority(self):
        with self.assertRaisesRegex(ValueError,'Only unchanged internally fresh analysis'):
            c._mint_context(self.root,copy.deepcopy(self.analysis),self.native,None,None,None)
        fake=c.SourceAdmissionContext(di._CONTEXT_KEY,str(self.root),self.analysis,digest(canonical(self.analysis)),
            digest(canonical(self.analysis['scanner'])),digest(canonical(self.native)),digest(canonical(None)),None,None)
        with self.assertRaisesRegex(ValueError,'Private fresh DI source context'):
            di.verify_di_admission(self.root,self.analysis,None,{'schema_version':1,'recipes':[]},_context=fake)

    def test_default_draft_keeps_all_source_authority_pending(self):
        self.assertEqual(set(self.documents['composition']['source_edges_status'].values()),{'pending'})
        self.assertEqual(self.report['source_closure'],'pending')
        self.assertNotIn('accepted',self.analysis['di'])


if __name__ == '__main__':
    parser=argparse.ArgumentParser();parser.add_argument('--php',default='php');args,rest=parser.parse_known_args()
    SourceDITests.php=args.php
    if args.php == 'target':
        c.target_php=record_target
    unittest.main(argv=[__file__,*rest])

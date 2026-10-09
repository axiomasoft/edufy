#!/usr/bin/env python3
"""Read-only compiler regressions. Mutated documents exist only in memory."""
import copy
import json
import tempfile
from pathlib import Path
import unittest
from unittest.mock import patch
import composition as c

class CompositionTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.documents = {p: c.read(p) for directory in ['architecture/manifests', 'architecture/composition']
                         for p in (c.ROOT / directory).glob('*.json') if p.name != 'schema.json'}
        _, cls.current_baseline = c.compile_documents(strict=False)

    def run_mutation(self, mutate, error):
        documents = copy.deepcopy(self.documents)
        mutate(documents)
        original_read = c.read
        with patch.object(c, 'read', side_effect=lambda path: copy.deepcopy(documents[path]) if path in documents else original_read(path)):
            with self.assertRaisesRegex(c.CompositionError, error): c.compile_documents(strict=False)

    def fragment(self, documents, runtime='school'):
        return documents[c.ROOT / 'architecture/composition' / (runtime + '.json')]

    def test_real_structure_and_models(self):
        documents, report = c.compile_documents(strict=False)
        self.assertEqual((report['modules'], report['profiles'], report['process_pairs']), (21, 15, 56))
        self.assertEqual(report['a1_total'], 2086)
        self.assertGreater(report['a1_pending'], 0)
        self.assertEqual(documents['composition']['source_edges'], {})
        for profile in documents['composition']['profiles'].values():
            for model in profile['models']:
                self.assertNotIn('\\\\', model)
                self.assertIn(model.split('\\')[0], profile['modules'])
            for process in profile['processes'].values():
                self.assertEqual(len(c.digest(c.canonical({'process': process, 'records': {
                    key: documents['composition']['records'][key] for key in process['records']}}))), 64)

    def test_di_admission_draft_closed_fields_and_distinct_policies(self):
        documents, report = c.compile_structure_inputs(strict=False)
        self.assertEqual(set(documents['composition']['source_edges_status'].values()), {'pending'})
        hashes = set()
        for profile in documents['composition']['profiles'].values():
            for process in profile['processes'].values():
                admission = process['di_admission']
                self.assertEqual(set(admission), {'schema_version', 'audit', 'policy_sha256', 'recipes_sha256'})
                self.assertEqual(admission['audit']['path'], 'runtime/di-admission.json')
                hashes.add(admission['policy_sha256'])
        self.assertEqual(len(hashes), report['process_pairs'])

    def test_di_context_invalid_selector_capability_and_source_descriptor(self):
        def mutate(documents, mode):
            provider = self.fragment(documents)['records'][0]
            descriptor = dict(provider['source'], symbol=provider['target'] + '::register', start_line=1, end_line=1)
            descriptor.pop('line', None)
            record = self.add_record(documents, 'di_context', target=provider['target'], provider=provider['id'],
                capability='school.business', parameter='value', selector='parameter_name', lifetime='invocation',
                factory={'class':provider['target'], 'method':'register', 'source':copy.deepcopy(descriptor)},
                target_source=copy.deepcopy(descriptor), registration_source=copy.deepcopy(descriptor))
            if mode == 'selector': record['selector']='type'
            elif mode == 'capability': record['capability']=None
            else: record['target_source']['accepted']=True
        for mode, message in [('selector','selector/lifetime'), ('capability','capability required'), ('source','target_source fields')]:
            with self.subTest(mode=mode):
                self.run_mutation(lambda documents: mutate(documents,mode), message)

    def test_strict_fails_pending_coverage(self):
        with self.assertRaisesRegex(c.CompositionError, 'coverage incomplete'): c.compile_documents(strict=True)

    def test_unknown_field(self):
        self.run_mutation(lambda d: self.fragment(d)['records'][0].update(fake=True), 'unknown fields')

    def test_unknown_kind(self):
        self.run_mutation(lambda d: self.fragment(d)['records'][0].update(kind='wildcard'), 'Unknown record kind')

    def test_duplicate_id(self):
        self.run_mutation(lambda d: self.fragment(d)['records'].append(copy.deepcopy(self.fragment(d)['records'][0])), 'Duplicate record ID')

    def test_unknown_process(self):
        self.run_mutation(lambda d: self.fragment(d)['records'][0].update(processes=['cron']), 'Unknown/empty process')

    def test_foreign_module(self):
        self.run_mutation(lambda d: self.fragment(d)['records'][0].update(source=copy.deepcopy(self.fragment(d, 'identity')['records'][0]['source'])), 'Foreign owner source')

    def test_foreign_provider(self):
        self.run_mutation(lambda d: self.fragment(d)['records'][0].update(target='Identity\\IdentityServiceProvider'), 'Foreign executable class')

    def test_foreign_package_consumer(self):
        def mutate(d):
            source = next(r['source'] for r in self.fragment(d, 'community')['records'] if r['kind'] == 'package')
            self.fragment(d)['records'][0]['source'] = source
        self.run_mutation(mutate, 'Forbidden package consumer')

    def test_stale_source_hash(self):
        self.run_mutation(lambda d: self.fragment(d)['records'][0]['source'].update(sha256='0' * 64), 'stale source hash')

    def test_path_escape(self):
        self.run_mutation(lambda d: self.fragment(d)['records'][0]['source'].update(path='../composer.json'), 'Unsafe path')

    def test_unknown_dependency(self):
        self.run_mutation(lambda d: self.fragment(d)['records'][0].update(depends_on=['unknown']), 'Unknown record dependency')

    def test_dependency_cycle(self):
        self.run_mutation(lambda d: self.fragment(d)['records'][0].update(depends_on=[self.fragment(d)['records'][0]['id']]), 'dependency cycle')

    def test_foreign_dependency(self):
        self.run_mutation(lambda d: self.fragment(d)['records'][0].update(depends_on=['identity.provider.Identity']), 'Foreign record dependency')

    def test_unknown_a1(self):
        self.run_mutation(lambda d: self.fragment(d)['records'][0].update(a1_ids=['registration-missing']), 'Unknown A1')

    def test_pending_provider_cannot_hide_load(self):
        self.run_mutation(lambda d: self.fragment(d)['records'][0].update(disposition='pending_capability',capability='school.business'), 'Pending declaration')

    def test_pending_operation_requires_capability(self):
        def mutate(d):
            r=next(r for r in self.fragment(d, 'framework')['records'] if r['kind']=='route')
            r.update(disposition='pending_capability')
        self.run_mutation(mutate, 'requires capability')

    def test_unknown_capability(self):
        self.run_mutation(lambda d: self.fragment(d)['records'][0].update(capability='missing'), 'Unknown capability')

    def test_duplicate_json_keys_and_float_fingerprint(self):
        with self.assertRaisesRegex(c.CompositionError, 'Floats'): c.canonical({'ratio': 1.5})
        with patch.object(Path, 'read_text', return_value='{"duplicate":1,"duplicate":2}'):
            with self.assertRaisesRegex(c.CompositionError, 'Duplicate JSON key'): c.read(Path('memory.json'))
        self.assertEqual(c.canonical({'б': {}, 'a': ['z','a']}), '{"a":["z","a"],"б":{}}'.encode())

    def add_record(self, documents, kind, runtime='school', **fields):
        provider = copy.deepcopy(self.fragment(documents, runtime)['records'][0])
        record = {key: provider[key] for key in c.COMMON if key in provider}
        record.update(id='repair.' + kind, kind=kind, target='repair.' + kind, a1_ids=[])
        record.update(fields)
        self.fragment(documents, runtime)['records'].append(record)
        return record

    def test_route_and_command_paths_are_checked(self):
        for kind, fields in [('route', {'action': 'SchoolOrg\\SchoolOrgServiceProvider@boot', 'uri': 'repair', 'methods': ['GET']}),
                             ('command', {'class': 'SchoolOrg\\SchoolOrgServiceProvider'})]:
            for path, error in [('../outside.php', 'Unsafe path'), ('Modules/Identity/src/IdentityServiceProvider.php', 'Foreign owner path')]:
                with self.subTest(kind=kind, path=path):
                    self.run_mutation(lambda d: self.add_record(d, kind, path=path, **fields), error)

    def test_nonexistent_own_provider(self):
        self.run_mutation(lambda d: self.fragment(d)['records'][0].update(target='SchoolOrg\\DoesNotExist'), 'Missing actual class')

    def test_foreign_event_and_abstract(self):
        self.run_mutation(lambda d: self.add_record(d, 'handler', event='Identity\\IdentityServiceProvider', **{'class': 'SchoolOrg\\SchoolOrgServiceProvider'}), 'Foreign executable class')
        self.run_mutation(lambda d: self.add_record(d, 'binding', abstract='Identity\\IdentityServiceProvider'), 'Foreign executable class')

    def test_foreign_replacement(self):
        self.run_mutation(lambda d: self.fragment(d)['records'][0].update(disposition='replaced', replacement_id='identity.provider.Identity'), 'Foreign replacement record')

    def test_replacement_kind_and_roles_and_cycle(self):
        def mutate(d, failure):
            first = self.fragment(d)['records'][0]
            replacement = copy.deepcopy(first)
            replacement.update(id='repair.replacement', target=first['target'] + 'Unused')
            # Keep a valid provider target; duplicate targets are irrelevant to these earlier failures.
            replacement['target'] = first['target']
            self.fragment(d)['records'].append(replacement)
            first.update(disposition='replaced', replacement_id=replacement['id'])
            if failure == 'kind': replacement.update(kind='binding', abstract='service'); replacement.pop('registration_mode')
            elif failure == 'roles': replacement['processes'] = ['http']
            else: replacement['depends_on'] = [first['id']]
        for failure, error in [('kind', 'Invalid replacement'), ('roles', 'Replacement absent'), ('cycle', 'dependency cycle')]:
            with self.subTest(failure=failure): self.run_mutation(lambda d: mutate(d, failure), error)

    def test_callback_descriptor_requires_line_and_exact_shape(self):
        for mutation, error in [(lambda cb: cb.pop('line'), 'required fields'),
                                (lambda cb: cb.update(symbol='foreign'), 'unknown fields'),
                                (lambda cb: cb.update(line=999999), 'outside source'),
                                (lambda cb: cb.update(path='../outside.php'), 'Unsafe path')]:
            def mutate(d):
                provider = self.fragment(d)['records'][0]
                callback = dict(provider['source'], line=1)
                mutation(callback)
                self.add_record(d, 'settings', target='scope:repair', callbacks={'authorize': callback})
            with self.subTest(error=error): self.run_mutation(mutate, error)

    def test_legitimate_lazy_skeleton_and_callback_records(self):
        documents = copy.deepcopy(self.documents)
        provider = self.fragment(documents)['records'][0]
        self.add_record(documents, 'binding', abstract='lazy.service', concrete=provider['target'], lifetime='singleton')
        self.add_record(documents, 'settings', target='scope:repair', callbacks={'authorize': dict(provider['source'], line=1)})
        self.add_record(documents, 'attachment', callbacks={'visibility': dict(provider['source'], line=1), 'archive_policy': None, 'named_file_references': None})
        self.add_record(documents, 'command', **{'class': provider['target'], 'disposition': 'declaration_only'})
        original_read = c.read
        with patch.object(c, 'read', side_effect=lambda path: copy.deepcopy(documents[path]) if path in documents else original_read(path)):
            _, report = c.compile_documents(strict=False)
        self.assertEqual(report['records'], self.current_baseline['records'] + 4)
        self.assertEqual((report['a1_attributed'], report['a1_pending']),
                         (self.current_baseline['a1_attributed'], self.current_baseline['a1_pending']))

    def test_symlink_source_is_denied_without_writes(self):
        original = Path.is_symlink
        with patch.object(Path, 'is_symlink', lambda path: path == c.ROOT / 'Modules' / 'SchoolOrg' or original(path)):
            with self.assertRaisesRegex(c.CompositionError, 'Symlink not allowed'):
                c.compile_documents(strict=False)

    def test_class_declaration_must_match_actual_namespace(self):
        provider = self.fragment(self.documents)['records'][0]
        path = c.ROOT / provider['source']['path']
        original = Path.read_text
        with patch.object(Path, 'read_text', lambda current, *args, **kwargs: '<?php namespace SchoolOrg; final class OtherProvider {}' if current == path else original(current, *args, **kwargs)):
            with self.assertRaisesRegex(c.CompositionError, 'Missing actual class'):
                c.compile_documents(strict=False)

    def test_named_callbacks_and_provider_are_required(self):
        def mutate(documents, failure):
            provider = self.fragment(documents)['records'][0]
            callback = dict(provider['source'], line=1)
            record = self.add_record(documents, 'settings', target='scope:repair', callbacks={'authorize': callback})
            if failure == 'provider': record.pop('provider')
            elif failure == 'names': record['callbacks'] = {'invented': callback}
            else: record['callbacks']['authorize'] = dict(self.fragment(documents, 'identity')['records'][0]['source'], line=1)
        for failure, error in [('provider', 'required fields'), ('names', 'callback set differs'), ('foreign', 'Callback must stay')]:
            with self.subTest(failure=failure): self.run_mutation(lambda d: mutate(d, failure), error)

    def test_provider_source_and_target_must_agree(self):
        def mutate(documents):
            records = self.fragment(documents)['records']
            first = records[0]
            other = next(record for record in records if record['kind'] == 'provider' and record['target'].startswith('Contingent\\'))
            first['source'] = copy.deepcopy(other['source'])
        self.run_mutation(mutate, 'Provider declaration/source mismatch')
        self.run_mutation(lambda d: self.fragment(d)['records'][0].update(provider='Contingent\\ContingentServiceProvider'), 'Provider target/provider mismatch')

    def edge_input(self, document):
        owners = {'school': ['SchoolOrg']}
        with patch.object(Path, 'exists', return_value=True), patch.object(c, 'read', return_value=document):
            return c.source_edges(c.ROOT, owners, {}, {}, strict=False)

    def test_source_edge_unknown_fields(self):
        with self.assertRaisesRegex(c.CompositionError, 'unknown fields'):
            self.edge_input({'schema_version':1,'source_edges':{},'source_edges_status':{'school':'pending'},'invented':True})

    def test_accepted_edge_status_requires_coverage(self):
        with self.assertRaisesRegex(c.CompositionError, 'coverage input'):
            self.edge_input({'schema_version':1,'source_edges':{},'source_edges_status':{'school':'accepted'}})

    def test_inert_edge_requires_operation_admission(self):
        edge={'runtime':'school','target':'Identity\\Foreign','source':self.fragment(self.documents)['records'][0]['source'],'load_stage':'inert_body'}
        with self.assertRaisesRegex(c.CompositionError, 'named admission'):
            self.edge_input({'schema_version':1,'source_edges':{'edge':edge},'source_edges_status':{'school':'pending'}})

    def test_symbolic_event_requires_exact_registration_witness(self):
        def mutate(documents):
            handler = next(r for r in self.fragment(documents, 'files')['records'] if r['kind'] == 'handler')
            handler.update(event='Identity\\InventedForeignEvent', event_semantics='symbolic')
        self.run_mutation(mutate, 'exact AST Event::listen literal')

    def test_handler_and_ability_need_real_public_callable(self):
        def handler_mutation(documents, mode):
            record = next(r for r in self.fragment(documents, 'files')['records'] if r['kind'] == 'handler')
            record['method'] = 'doesNotExist'
            if mode == 'interface':
                record['class'] = 'Files\\Contracts\\AttachableVisibility'
        for mode, expected in [('interface', 'concrete class'), ('method', 'callable method')]:
            with self.subTest(mode=mode):
                self.run_mutation(lambda d: handler_mutation(d, mode), expected)
        def ability_mutation(documents):
            record = next(r for r in self.fragment(documents, 'identity')['records'] if r['kind'] == 'ability')
            record['method'] = 'doesNotExist'
        self.run_mutation(ability_mutation, 'callable method')

    def test_callable_inheritance_traits_and_visibility_without_autoload(self):
        parent = c.ROOT / 'storage/hybrid/source-coverage'
        parent.mkdir(parents=True, exist_ok=True)
        with tempfile.TemporaryDirectory(prefix='callable-', dir=parent) as directory:
            source = Path(directory) / 'callables.php'
            source.write_text('''<?php namespace CallableFixture;
                trait Handles { public function handle() {} protected function secret() {} }
                class Base { public function inherited() {} }
                class Concrete extends Base { use Handles { secret as public published; } }
                interface Listener { public function handle(); }
                abstract class AbstractListener { abstract public function handle(); }
                throw new \\RuntimeException('Source must never execute');
            ''')
            relative = source.relative_to(c.ROOT).as_posix()
            resolver = lambda name: relative
            for method in ('handle', 'inherited', 'published'):
                c.callable_method(c.ROOT, 'CallableFixture\\Concrete', method, resolver)
            for class_name, method in [('Concrete', 'secret'), ('Concrete', 'missing'), ('Listener', 'handle'), ('AbstractListener', 'handle')]:
                with self.assertRaises(c.CompositionError):
                    c.callable_method(c.ROOT, 'CallableFixture\\' + class_name, method, resolver)

if __name__ == '__main__': unittest.main()

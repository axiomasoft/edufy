#!/usr/bin/env python3
"""Pure parser/manifest regressions: no PHP application or database execution."""
import importlib.util
import json
from pathlib import Path
import unittest
from unittest.mock import patch

SPEC = importlib.util.spec_from_file_location('data_discovery', Path(__file__).with_name('discover-data.py'))
discovery = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(discovery)


class ParserTests(unittest.TestCase):
    def test_reachable_helper_after_down_and_down_only_sql(self):
        path = 'virtual-migration.php'
        source = """<?php
return new class {
 public function up() { $this->late(); }
 public function down() { DB::statement('CREATE TABLE down_only (id int)'); }
 private function late() { DB::statement('CREATE TABLE up_helper (id int)'); }
};
"""
        tokens = discovery.tokenize_sql_sources({path: source})[path]
        active, methods = discovery.reachable_migration(source, tokens['methods'])
        self.assertEqual(['late', 'up'], methods)
        self.assertIn('up_helper', active)
        self.assertNotIn('down_only', active)

    def test_group_import_alias_and_nested_helper_resolution(self):
        php = """<?php
use Contingent\\Domain\\Models\\{SchoolStaff as Staff, StudentTransfer};
$target = (new Staff)->getTable();
private function table(): string { return $target; }
"""
        resolver = discovery.Resolver(php, {'Contingent\\Domain\\Models\\SchoolStaff': {'table': 'idt_school_staff'}}, {})
        self.assertEqual('idt_school_staff', resolver.resolve('$this->table()'))
        self.assertIsNone(resolver.resolve('$runtimeTable'))
        self.assertIsNone(resolver.resolve('(new Unknown)->getTable()'))

    def test_balanced_closure_ignores_apostrophe_and_parentheses_in_comments(self):
        php = "Schema::create((new Staff)->getTable(), function ($table) { // owner's (table\n $table->string('a)'); /* ) */ });"
        match, args, end = next(discovery.calls(php, r'Schema::create'))
        self.assertEqual('(new Staff)->getTable()', args[0])
        self.assertEqual(len(php) - 2, end)

    def test_config_table_mapping_and_cast(self):
        resolver = discovery.Resolver('', {}, {'az-guard.table_names.direct_grants': 'az_direct_grants', 'az-guard-context.table_names.context_roles': 'az_guard_context_roles'})
        self.assertEqual('az_direct_grants', resolver.resolve("$t['direct_grants'] ?? 'wrong_default'"))
        self.assertEqual('az_guard_context_roles', resolver.resolve("(string) config('az-guard-context.table_names.context_roles', 'fallback')"))


class ManifestTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.outputs, cls.summary = discovery.run()
        cls.manifest = cls.outputs[discovery.MANIFEST]
        cls.objects = {o['id']: o for o in cls.manifest['objects']}

    def test_all_installed_migrations_and_package_load_distinction(self):
        self.assertEqual([], self.summary['errors'])
        self.assertEqual((207, 2, 19), tuple(self.summary[k] for k in ('module_migrations', 'root_migrations', 'package_migrations')))
        context = [m for m in self.manifest['migrations'] if '/azguard-context/' in m['path']]
        self.assertEqual(2, len(context))
        self.assertTrue(all(m['load_state'] == 'published_only_not_loaded' for m in context))

    def test_ownership_follows_creators_not_historical_prefixes(self):
        for name, owner in {'idt_school_staff': 'Contingent', 'idt_knowledge_map': 'AiCore', 'org_regions': 'Government', 'jrn_school_analytics_daily': 'Analytics', 'chatom_messages': 'Messenger'}.items():
            self.assertEqual(owner, self.objects['table:' + name]['owner_module'])

    def test_missing_schema_and_analysis_fixture_are_not_real_tables(self):
        self.assertNotIn('table:crs_courses', self.objects)
        self.assertEqual('blocked_missing_implementation', self.objects['absent_table_reference:crs_courses']['status'])
        self.assertNotIn('table:related_school_tenancy_fixture', self.objects)
        self.assertEqual(1, self.summary['excluded_analysis_fixtures'])

    def test_dynamic_trigger_not_misattributed_to_following_sessions_trigger(self):
        session = self.objects['trigger:sessions.idt_canonical_reference']
        self.assertEqual(82, session['source']['line'])
        registration = self.objects['trigger:org_club_members.idt_canonical_reference']
        self.assertEqual('Clubs', registration['owner_module'])
        self.assertEqual('Identity', registration['function_owner'])
        self.assertEqual('expected_dynamic_registration_not_live_catalog_verified', registration['status'])

    def test_unknown_query_table_fails_closed_without_modifying_checkout(self):
        original = discovery.read
        target = 'Modules/AiCore/src/Application/Maintenance/EnsureTaskPartitions.php'
        def changed(path):
            text = original(path)
            return text + "\nDB::table('new_unowned_business_table')->get();\n" if str(path) == target else text
        with patch.object(discovery, 'read', side_effect=changed):
            _, summary = discovery.run()
        self.assertTrue(any('new_unowned_business_table' in error for error in summary['errors']))
        self.assertTrue(any('Stale manual attribution' in error for error in summary['errors']))

    def test_unknown_raw_select_is_retained_and_rejected(self):
        original = discovery.read
        target = 'Modules/AiCore/src/Application/Maintenance/EnsureTaskPartitions.php'
        def changed(path):
            text = original(path)
            return text + "\nDB::select('SELECT id FROM unknown_raw_business_table');\n" if str(path) == target else text
        with patch.object(discovery, 'read', side_effect=changed):
            outputs, summary = discovery.run()
        self.assertTrue(any('raw_sql_table_identifier: unknown_raw_business_table' in error for error in summary['errors']))
        candidates = outputs[discovery.ART / 'discovery.json']['candidates']
        self.assertTrue(any(c['expression'] == 'unknown_raw_business_table' and c['status'] == 'unresolved' for c in candidates))

    def test_known_sequence_and_dynamic_from_are_reviewable_dependencies(self):
        links = self.outputs[discovery.LEDGER]['links']
        self.assertTrue(any(l['source']['path'].endswith('CachedSettingsRepository.php') and l['source']['line'] == 180 and l['owner_object'] == 'sequence:set_value_revisions' for l in links))
        self.assertTrue(any(l['source']['path'].endswith('AiTaskPayloadRetentionPolicy.php') and l['source']['line'] == 69 and l['owner_object'] == 'partition_family:ai_task_payloads_y{ISO_YEAR}_w{WEEK}' for l in links))
        constraint = self.objects['constraint:bil_payment_webhooks_status_domain']
        self.assertTrue(any(s['path'].endswith('2026_09_19_180000_add_webhook_retry_fields.php') and s['line'] == 54 for s in constraint['creation_sources']))

    def test_new_dynamic_creation_without_review_fails_closed(self):
        original = discovery.read
        target = 'Modules/Files/database/migrations/2026_09_14_050100_create_att_files_table.php'
        def changed(path):
            text = original(path)
            return text.replace('public function up(): void', "public function up(): void").replace('Schema::create(', 'Schema::create($unknown, function () {}); Schema::create(', 1) if str(path) == target else text
        with patch.object(discovery, 'read', side_effect=changed):
            _, summary = discovery.run()
        self.assertTrue(any('unresolved_schema_create' in error and '$unknown' in error for error in summary['errors']))

    def test_manual_metadata_cannot_introduce_unknown_semantic_owner(self):
        original = discovery.read
        def changed(path):
            text = original(path)
            if str(path) == str(discovery.ART / 'manual-attribution.json'):
                metadata = json.loads(text)
                metadata['links'][0]['owner_module'] = 'UnknownOwner'
                return json.dumps(metadata)
            return text
        with patch.object(discovery, 'read', side_effect=changed):
            _, summary = discovery.run()
        self.assertTrue(any('Unknown owner_module in link' in error for error in summary['errors']))

    def test_technical_carriers_do_not_claim_first_domain_as_owner(self):
        for instance in self.objects['table:domain_event_outbox']['target_instances']:
            self.assertEqual('service_owned_technical_carrier', instance['ownership_kind'])
            self.assertNotIn('owner_module', instance)
        self.assertNotIn('admin', [i['service'] for i in self.objects['table:domain_event_outbox']['target_instances']])
        self.assertEqual({'identity', 'government', 'school'}, {i['service'] for i in self.objects['table:roles']['target_instances']})


if __name__ == '__main__':
    unittest.main(verbosity=2)

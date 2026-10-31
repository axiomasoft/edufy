#!/usr/bin/env python3
"""No-Docker regression tests for audit measurement/equivalence, using a disposable canonical-CLI double."""
import contextlib
import copy
import importlib
import io
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import time
import unittest
from unittest.mock import patch

AUDIT = Path(__file__).resolve().parents[2] / 'audits/2026-10-30-validation-performance'
sys.path.insert(0, str(AUDIT))
benchmark = importlib.import_module('benchmark')
measurement = importlib.import_module('measurement')
summary = importlib.import_module('summarize')

FAKE_SUITE = '''#!/usr/bin/env python3
import hashlib, json, os, pathlib, sys, time
root = pathlib.Path.cwd()
timing = pathlib.Path(os.environ['EDUFY_TIMING_FILE'])
run = 'fake_' + str(os.getpid())
fault = os.environ.get('MEASURE_FAULT', '')
batch = sys.argv[1] == '--batch'
tuples = json.loads(pathlib.Path(sys.argv[2]).read_text()) if batch else [dict(zip(['service','module','suite'],sys.argv[1:4]), **({'filter':sys.argv[4][9:]} if len(sys.argv)>4 else {}))]
def event(kind):
    row = {'event':kind, 'id':run, 'mono_ns':time.monotonic_ns(), 'run_id':run}
    row.update({'name':'suite','parent':None} if kind=='start' else {'exit':1 if fault=='failure' else 0,'outcome':'failed' if fault=='failure' else 'completed'})
    with timing.open('a') as target: target.write(json.dumps(row)+'\\n')
event('start')
directory = root / 'storage/hybrid/suite'
directory.mkdir(parents=True,exist_ok=True)
aggregated = []
for index, item in enumerate(tuples, 1):
    case_run = run+'_'+str(index) if batch else run
    result = {'kind':'module','target':item['module'],'service':item['service'],'suite':item['suite'],
              'run_id':case_run,'status':'failed' if fault=='failure' else 'passed','runner_exit':1 if fault=='failure' else 0,
              'exit':1 if fault=='failure' else 0,'tests':0 if fault=='zero' else 1,'passed':0 if fault=='zero' else 1,
              'failed':0,'errors':0,'skipped':0,'assertions':2 if batch and fault=='mismatch' else 1,
              'test_ids_sha256':'a'*64,'providers':('apps/'+item['service']+'/bootstrap/providers.php' if item['suite']=='integration' else ['Provider']),
              'closure':[item['module']],'discovered':1,'messages':[],
              'files':{'modules/'+item['service']+'/'+item['module']+'/tests/Feature/ExampleTest.php':{'passed':1,'failed':0,'errors':0,'skipped':0}},
              'trace':{'window':{'started':time.time(),'finished':time.time()},'revision':'b'*40,
                       'inputs':{'sha256':'c'*64,'files':1,'dirs':['modules/'+item['service']+'/'+item['module'],'apps/'+item['service'],'packages']},
                       'storage':'apps/'+item['service']+'/storage/framework/testing/runs/'+case_run,
                       'fake_drivers':{'EXAMPLE_DRIVER':'fake'},'contracts':'none: fake driver',
                       'database':{'endpoint':'pgsql:5432/edufy_'+case_run+'_test','schema':item['service'],'login':'edufy_baseline',
                                   'schemas_with_tables':[item['service']],
                                   'migrations':{'count':1,'names':['migration'],'sha256':hashlib.sha256(b'migration').hexdigest()}},
                       'application':{'service':item['service'],'providers':['Provider'],
                                      'composition':'whole application' if item['suite']=='integration' else 'narrowed',
                                      'drivers':{'cache':'array','queue':'sync','session':'array','mail':'array','filesystem':'testing'},
                                      'database':{'database':'edufy_'+case_run+'_test','host':'pgsql','port':'5432','username':'edufy_baseline','search_path':item['service']},
                                      'run_id':case_run}}}
    if item['suite']=='unit':
        result['trace'].pop('database')
        result['trace']['application']=None
    if fault=='no-trace': result.pop('trace')
    if fault=='duplicate-run': result['run_id']='same_invalid'
    if fault=='empty-ids': result['test_ids_sha256']=hashlib.sha256(b'[]').hexdigest()
    if fault=='unknown-revision': result['trace']['revision']='unknown'
    if fault=='bad-window': result['trace']['window']['finished']=0
    if fault=='missing-inputs': result['trace'].pop('inputs')
    if fault=='missing-providers': result.pop('providers')
    if fault=='missing-application': result['trace'].pop('application')
    if fault=='wrong-composition': result['trace']['application']['composition']='unknown'
    if fault=='unguarded-storage': result['trace']['storage']='shared/storage'
    if fault=='dev-endpoint': result['trace']['database']['endpoint']='pgsql:5432/development'
    if fault=='wrong-role': result['trace']['database']['login']='unknown_role'
    path = directory / run / ('tuple-'+str(index)+'.json') if batch else directory / (run+'.json')
    if fault!='missing':
        path.parent.mkdir(parents=True,exist_ok=True)
        path.write_text(json.dumps(result))
    aggregated.append(dict(item,status='passed',raw_exit=0,run_id=case_run))
    if fault=='mutate': (root/'modules/commerce/Billing/src/Example.php').write_text('<?php // mutated')
    time.sleep(0.06)
if batch:
    (directory/run).mkdir(exist_ok=True)
    (directory/run/'batch.json').write_text(json.dumps({'status':'passed','exit':0,'tuples':aggregated}))
if fault!='incomplete': event('end')
raise SystemExit(1 if fault=='failure' else 0)
'''


class MeasurementTests(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='edufy-measurement-tests-')
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)
        self.evidence = self.root / 'evidence'
        self.evidence.mkdir()
        suite = self.root / 'tools/bin/suite'
        suite.parent.mkdir(parents=True)
        suite.write_text(FAKE_SUITE)
        suite.chmod(0o755)
        (self.root / 'tools/bin/test').write_text('<?php // harness')
        source = self.root / 'modules/commerce/Billing/src/Example.php'
        source.parent.mkdir(parents=True)
        source.write_text('<?php // original')
        for service, modules in [('commerce', ['Billing', 'Marketplace']), ('identity', ['Identity'])]:
            app = self.root / 'apps' / service
            app.mkdir(parents=True)
            (app / 'service.json').write_text(json.dumps({'id':service,'modules':modules,'db':{'schema':service}}))
            (app / 'composer.json').write_text('{}')
            (app / 'composer.lock').write_text(json.dumps({'packages':[], 'packages-dev':[]}))
            (app / 'artisan').write_text('<?php')
            for name in ['bootstrap/providers.php', 'bootstrap/app.php', 'config/app.php', 'routes/web.php']:
                path = app / name
                path.parent.mkdir(exist_ok=True)
                path.write_text('<?php // composition source')
            for module in modules:
                directory = self.root / 'modules' / service / module
                directory.mkdir(parents=True, exist_ok=True)
                (directory / 'composer.json').write_text(json.dumps({'name':'edufy/'+module.lower()}))
        owner = self.root / 'modules/identity/Identity/src/Owner.php'
        owner.parent.mkdir()
        owner.write_text('<?php // fixture owner source')
        boundary = source.parents[1] / 'tests/owner-boundaries.json'
        boundary.parent.mkdir()
        boundary.write_text(json.dumps({'tests':[{'class':'OwnerCase','owners':['identity']}]}))
        private = self.root / '.private/example/src/Private.php'
        private.parent.mkdir(parents=True)
        private.write_text('<?php // private path package source')
        (self.root / 'apps/identity/composer.lock').write_text(json.dumps({'packages':[
            {'name':'example/private','dist':{'type':'path','url':'../../.private/example'}}]}))
        audit = self.root / 'audits/2026-10-30-validation-performance'
        audit.mkdir(parents=True)
        for name in ['benchmark.py','measurement.py','summarize.py']:
            shutil.copyfile(AUDIT / name, audit / name)
        self.tuples = [dict(service='commerce', module='Billing', suite=contour, filter='Case with space')
                       for contour in ['application', 'integration']]
        self.batch = self.root / 'tuples.json'
        self.batch.write_text(json.dumps(self.tuples))

    def benchmark(self, series='arbitrary-review-2026', rounds=1, fault=None):
        output = io.StringIO()
        with patch.object(benchmark, 'ROOT', self.root), contextlib.redirect_stdout(output), \
                patch.dict(os.environ, {'MEASURE_FAULT': fault or ''}), \
                patch.object(benchmark, 'runtime_identity', side_effect=self.identity):
            result = benchmark.main([series, 'paired', '--batch-file', str(self.batch),
                                     '--evidence-dir', str(self.evidence), '--rounds', str(rounds)])
        self.last_stdout = output.getvalue()
        return result

    def identity(self, root, env, with_database):
        return {'uid':env['EDUFY_TOOLS_UID'],'gid':env['EDUFY_TOOLS_GID'], 'images':{
            'tools':{'reference':'tools:fixture','id':'sha256:'+'a'*64},
            **({'pgsql':{'reference':'postgres:fixture','id':'sha256:'+'b'*64}} if with_database else {})}}

    def compare(self, series='arbitrary-review-2026'):
        rows, cases, _ = summary.load_samples(self.evidence, self.root)
        return summary.compare(rows, cases, series + ':serial', series + ':batch')

    def test_paired_arbitrary_series_survives_clean_ignored_storage(self):
        self.assertEqual(self.benchmark(rounds=3), 0)
        self.assertEqual(len(self.last_stdout.splitlines()), 6)
        self.assertLess(max(map(len, self.last_stdout.splitlines())), 1024)
        self.assertNotIn('inputs_before', self.last_stdout)
        shutil.rmtree(self.root / 'storage')
        report = self.compare()
        self.assertTrue(report['valid'], report)
        self.assertEqual(len(report['samples']), 3)
        self.assertIn('median_ratio_right_over_left', report)
        self.assertEqual(benchmark.schedule('paired', 3), [(0, 'serial'), (0, 'batch'), (1, 'batch'),
                                                         (1, 'serial'), (2, 'serial'), (2, 'batch')])
        self.assertFalse(any('storage/hybrid/suite' in str(path) for path in self.evidence.rglob('*')))

    def test_uid_gid_defaults_and_caller_values(self):
        with patch.dict(os.environ, {}, clear=True):
            env = benchmark.environment(Path('/tmp/test-timing'))
            self.assertEqual((env['EDUFY_TOOLS_UID'], env['EDUFY_TOOLS_GID']), (str(os.getuid()), str(os.getgid())))
        with patch.dict(os.environ, {'EDUFY_TOOLS_UID': '1234', 'EDUFY_TOOLS_GID': '4321'}):
            env = benchmark.environment(Path('/tmp/test-timing'))
            self.assertEqual((env['EDUFY_TOOLS_UID'], env['EDUFY_TOOLS_GID']), ('1234', '4321'))

    def test_nonstandard_series_and_baseline_candidate_code_changes(self):
        self.assertEqual(self.benchmark('before-vendor-snapshot'), 0)
        (self.root / 'tools/bin/test').write_text('<?php // optimized harness')
        self.assertEqual(self.benchmark('after-vendor-snapshot'), 0)
        rows, cases, _ = summary.load_samples(self.evidence, self.root)
        report = summary.compare(rows, cases, 'before-vendor-snapshot:serial', 'after-vendor-snapshot:batch')
        self.assertTrue(report['valid'], report)

    def test_missing_sample_rejects_comparison(self):
        self.benchmark(rounds=2)
        (self.evidence / 'arbitrary-review-2026-batch-1.json').unlink()
        self.assertFalse(self.compare()['valid'])

    def test_failure_zero_missing_incomplete_and_outcome_mismatch(self):
        for fault in ['failure', 'zero', 'missing', 'incomplete', 'mismatch', 'no-trace', 'duplicate-run', 'empty-ids']:
            with self.subTest(fault=fault):
                self.benchmark(series=fault, fault=fault)
                report = self.compare(fault)
                self.assertFalse(report['valid'], report)
                self.assertNotIn('median_ratio_right_over_left', report)

    def test_complete_canonical_trace_required_before_normalization(self):
        for fault in ['unknown-revision', 'bad-window', 'missing-inputs', 'missing-providers',
                      'missing-application', 'wrong-composition', 'unguarded-storage', 'dev-endpoint', 'wrong-role']:
            with self.subTest(fault=fault):
                self.benchmark(series=fault, fault=fault)
                self.assertFalse(self.compare(fault)['valid'])

    def test_conservative_source_closure_and_measurement_code_fingerprints(self):
        baseline = measurement.source_manifest(self.root, self.tuples, self.batch)
        self.assertEqual(set(baseline['services']), {'commerce', 'identity'})
        for relative, group in [
            ('modules/commerce/Marketplace/src/Other.php','workload'),
            ('apps/commerce/bootstrap/providers.php','workload'), ('apps/commerce/config/app.php','workload'),
            ('apps/commerce/routes/web.php','workload'), ('modules/identity/Identity/src/Owner.php','workload'),
            ('apps/identity/config/app.php','workload'), ('.private/example/src/Private.php','workload'),
            ('tools/testing/OwnerFixture.php','harness'),
            ('audits/2026-10-30-validation-performance/benchmark.py','harness'),
            ('audits/2026-10-30-validation-performance/measurement.py','harness')]:
            path = self.root / relative
            path.parent.mkdir(parents=True, exist_ok=True)
            original = path.read_bytes() if path.exists() else None
            path.write_bytes((original or b'') + b'\n// source mutation')
            self.assertNotEqual(baseline[group], measurement.source_manifest(self.root, self.tuples, self.batch)[group], relative)
            if original is None:
                path.unlink()
            else:
                path.write_bytes(original)
        self.assertEqual(baseline, measurement.source_manifest(self.root, self.tuples, self.batch))
        lock = self.root / 'apps/identity/composer.lock'
        original = lock.read_bytes()
        target = self.root / 'lock-target.json'
        target.write_bytes(original)
        lock.unlink()
        lock.symlink_to(target)
        with self.assertRaises(ValueError):
            measurement.source_manifest(self.root, self.tuples, self.batch)

    def test_runtime_identity_only_records_actual_image_ids_and_user(self):
        env = {'EDUFY_TOOLS_UID':'123','EDUFY_TOOLS_GID':'456'}
        config = {'services':{'tools':{'image':'tools:fixture','user':'123:456','environment':{'PASSWORD':'secret-value'}},
                              'pgsql':{'image':'postgres:fixture'}}}
        outputs = [json.dumps(config), 'sha256:'+'a'*64+'\n', 'sha256:'+'b'*64+'\n']
        with patch.object(measurement.subprocess, 'run', side_effect=[subprocess.CompletedProcess([],0,value) for value in outputs]):
            identity = measurement.runtime_identity(self.root, env, True)
        self.assertEqual(identity, self.identity(self.root, env, True))
        self.assertNotIn('secret-value', json.dumps(identity))
        changed_user = copy.deepcopy(config)
        changed_user['services']['tools']['user'] = '0:0'
        with patch.object(measurement.subprocess, 'run', return_value=subprocess.CompletedProcess([],0,json.dumps(changed_user))) as query:
            with self.assertRaises(ValueError):
                measurement.runtime_identity(self.root, env, True)
            self.assertEqual(query.call_count, 1)
        with patch.object(measurement.subprocess, 'run', return_value=subprocess.CompletedProcess([],1,'')):
            with self.assertRaises(ValueError):
                measurement.runtime_identity(self.root, env, True)
        with patch.object(measurement.subprocess, 'run', side_effect=[subprocess.CompletedProcess([],0,json.dumps(config)),
                                                                   subprocess.CompletedProcess([],0,'missing')]):
            with self.assertRaises(ValueError):
                measurement.runtime_identity(self.root, env, True)
        self.benchmark()
        path = self.evidence / 'arbitrary-review-2026-batch-0.json'
        row = json.loads(path.read_text())
        row['runtime_before']['images']['tools']['id'] = 'sha256:'+'e'*64
        row['runtime_after'] = copy.deepcopy(row['runtime_before'])
        path.write_text(json.dumps(row))
        self.assertFalse(self.compare()['valid'])
        row['runtime_before']['images'].pop('pgsql')
        row['runtime_after'] = copy.deepcopy(row['runtime_before'])
        path.write_text(json.dumps(row))
        self.assertFalse(self.compare()['valid'])

    def test_prior_manifest_version_cannot_be_upgraded_to_comparator(self):
        self.benchmark()
        path = self.evidence / 'arbitrary-review-2026-batch-0.json'
        row = json.loads(path.read_text())
        row['schema'] = 'validation-measurement/v2'
        path.write_text(json.dumps(row))
        rows, _, _ = summary.load_samples(self.evidence, self.root)
        old = next(value for value in rows if value['evidence_file'] == path.name)
        self.assertTrue(old['diagnostic_only'])
        self.assertFalse(self.compare()['valid'])

    def test_source_and_selector_mutation_fail_closed(self):
        self.benchmark('mutation', fault='mutate')
        self.assertFalse(self.compare('mutation')['valid'])
        self.benchmark('workload-before')
        source = self.root / 'modules/commerce/Billing/src/Example.php'
        source.write_text('<?php // different workload')
        self.benchmark('workload-after')
        rows, cases, _ = summary.load_samples(self.evidence, self.root)
        self.assertFalse(summary.compare(rows, cases, 'workload-before:serial', 'workload-after:batch')['valid'])
        manifest = measurement.source_manifest(self.root, self.tuples, self.batch)
        added = source.with_name('Added.php')
        added.write_text('<?php // new input')
        self.assertNotEqual(manifest, measurement.source_manifest(self.root, self.tuples, self.batch))
        added.unlink()
        self.assertEqual(manifest, measurement.source_manifest(self.root, self.tuples, self.batch))

    def test_capture_hash_mutation_and_missing_file_reject(self):
        self.benchmark()
        row = json.loads((self.evidence / 'arbitrary-review-2026-batch-0.json').read_text())
        record = next(item for item in row['canonical_results'] if item['kind'] == 'tuple')
        artifact = self.evidence / row['artifact_directory'] / record['path']
        original = artifact.read_bytes()
        artifact.write_bytes(original + b' ')
        self.assertFalse(self.compare()['valid'])
        artifact.unlink()
        self.assertFalse(self.compare()['valid'])

    def test_exclusive_evidence_and_report_no_overwrite(self):
        self.benchmark()
        sample = self.evidence / 'arbitrary-review-2026-serial-0.json'
        original = sample.read_bytes()
        with contextlib.redirect_stderr(io.StringIO()), self.assertRaises(SystemExit):
            self.benchmark()
        self.assertEqual(original, sample.read_bytes())
        report = self.evidence / 'new-report.json'
        with contextlib.redirect_stdout(io.StringIO()):
            self.assertEqual(summary.main(['--evidence-dir', str(self.evidence), '--compare',
                                           'arbitrary-review-2026:serial', 'arbitrary-review-2026:batch', '--out', str(report)]), 0)
        original = report.read_bytes()
        with self.assertRaises(FileExistsError), contextlib.redirect_stdout(io.StringIO()):
            summary.main(['--evidence-dir', str(self.evidence), '--out', str(report)])
        self.assertEqual(original, report.read_bytes())

    def test_historical_diagnostic_sample_readable_but_not_comparator(self):
        timing = self.evidence / 'legacy.timing.jsonl'
        timing.write_text(json.dumps(dict(event='start', id='x', name='suite', mono_ns=1, run_id='legacy')) + '\n')
        sample = dict(variant='legacy', workload='serial', elapsed_s=2, exit=124, timeout=True,
                      timing='old/repository/legacy.timing.jsonl')
        (self.evidence / 'legacy-serial-0.json').write_text(json.dumps(sample))
        rows, cases, _ = summary.load_samples(self.evidence, self.root)
        self.assertEqual(len(rows), 1)
        self.assertTrue(rows[0]['diagnostic_only'])
        self.assertFalse(rows[0]['valid_comparator'])
        self.assertFalse(summary.compare(rows, cases, 'legacy:serial', 'legacy:serial')['valid'])
        with contextlib.redirect_stdout(io.StringIO()):
            self.assertEqual(summary.main(['--evidence-dir', str(self.evidence)]), 0)

    def test_timing_corruption_and_parent_boundaries_rejected(self):
        self.benchmark()
        path = self.evidence / 'arbitrary-review-2026-batch-0.timing.jsonl'
        events = [json.loads(line) for line in path.read_text().splitlines()]
        events.append(events[0])
        path.write_text('\n'.join(map(json.dumps, events)) + '\n')
        self.assertFalse(self.compare()['valid'])
        self.assertIn('duplicate timing start', ' '.join(measurement.timing_report(path)['errors']))
        path.write_text('{broken\n')
        self.assertFalse(self.compare()['valid'])

    def test_attempt_and_experiment_budgets_before_any_child(self):
        with self.assertRaises(ValueError):
            benchmark.run_sample(self.root, self.evidence, 'timeout', 'serial', 0, 1, self.tuples,
                                 self.batch, time.monotonic() - 1)
        self.assertFalse((self.evidence / 'timeout-serial-0.json').exists())
        with self.assertRaises(ValueError):
            benchmark.schedule('paired', 4)
        with self.assertRaises(ValueError):
            benchmark.run_sample(self.root, self.evidence, 'timeout', 'serial', 0, 1, self.tuples,
                                 self.batch, time.monotonic() + 900, attempt_timeout=121)
        with patch.object(benchmark, 'command', return_value=[sys.executable, '-c', 'import time; time.sleep(10)']), \
                patch.object(benchmark, 'runtime_identity', side_effect=self.identity), contextlib.redirect_stdout(io.StringIO()):
            row = benchmark.run_sample(self.root, self.evidence, 'timeout', 'serial', 0, 1, self.tuples,
                                       self.batch, time.monotonic() + 900, attempt_timeout=0.3)
        self.assertEqual(row['exit'], 124)
        self.assertTrue(row['timeout'])
        self.assertLess(row['elapsed_s'], 1)


if __name__ == '__main__':
    unittest.main(verbosity=2)

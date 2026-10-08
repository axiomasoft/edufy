"""Materialize a conservative source/assertion ledger; never infer GREEN from names.

Historical evidence stays immutable. Assertion sites are textual carrier links,
not a semantic proof of an entire clause. Only explicit reviewed dispositions
below may change that boundary. Run after copying the current module evidence.
"""
from pathlib import Path
import hashlib
import importlib.util
import json
import re
import shlex
import sys
import xml.etree.ElementTree as ET

HERE = Path(__file__).resolve().parent
PLAN = HERE.parents[2]
ROOT = PLAN.parents[1]


def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def read(path):
    return json.loads(path.read_text())


def write(path, value):
    path.write_text(json.dumps(value, ensure_ascii=False, indent=2) + '\n')


REPAIRS = {
    12: ('P5.9', 'P5-canonical-identity.md', ['tests/Feature/Identity/CanonicalAccountTest.php', 'tests/Feature/Identity/CanonicalAccountConcurrencyTest.php']),
    105: ('P5.10', 'P5-author-payout.md', ['tests/Feature/Marketplace/AuthorPayoutTest.php', 'tests/Feature/Marketplace/AuthorPayoutConcurrencyTest.php']),
    107: ('P5.8', 'P5-academic-archive.md', ['tests/Feature/Journal/Attestation/AttestationTest.php']),
    110: ('P5.8', 'P5-academic-archive.md', ['tests/Feature/Contingent/Documents/StudentDocumentsTest.php']),
    111: ('P5.8', 'P5-academic-archive.md', ['tests/Feature/Contingent/EnrollmentOrderContractTest.php']),
    126: ('P5.7', 'P5-privacy-review.md', ['tests/Feature/Social/ConsentRevocationReviewTest.php']),
    132: ('P5.7', 'P5-privacy-review.md', ['tests/Feature/Moderation/PendingSnapshotAccessTest.php']),
    133: ('P5.7', 'P5-privacy-review.md', ['tests/Feature/AiCore/PersonalData/ConsentExclusionReviewTest.php']),
    139: ('P5.8', 'P5-academic-archive.md', ['tests/Feature/Journal/FinalizedStatementTest.php', 'tests/Feature/Files/AcademicArchiveLifecycleTest.php']),
}


_CLASS_SOURCES = None


def junit_source_path(case):
    global _CLASS_SOURCES
    reported = case.get('file', '').split('::')[0].removeprefix('/var/www/html/')
    if (ROOT / reported).is_file():
        return reported
    # Legacy JUnit/TestDox may report a label, a short class, or a class whose
    # filename differs. Require an exact declaration and a unique source.
    if _CLASS_SOURCES is None:
        _CLASS_SOURCES = {}
        test_sources = list((ROOT / 'tests').rglob('*.php'))
        test_sources += [p for p in (ROOT / 'Modules').rglob('*.php') if '/tests/' in str(p)]
        for path in test_sources:
            source = path.read_text()
            ns = re.search(r'^namespace\s+([^;]+);', source, re.M)
            for cls in re.findall(r'\b(?:final\s+|abstract\s+)?class\s+(\w+)\s+(?:extends|implements|\{)', source):
                fqn = (ns.group(1) + '\\' if ns else '') + cls
                for key in {fqn, cls}:
                    _CLASS_SOURCES.setdefault(key, set()).add(str(path.relative_to(ROOT)))
    fqn = re.sub(r'\\+', lambda _m: '\\', case.get('class', ''))
    candidates = _CLASS_SOURCES.get(fqn, set())
    return next(iter(candidates)) if len(candidates) == 1 else reported


def carrier(path, manifests, runs):
    p = ROOT / path
    if not p.is_file():
        return {'path': path, 'status': 'missing-carrier'}
    lines = p.read_text().splitlines()
    test = 'shared fixture/helper'
    sites = []
    for n, line in enumerate(lines, 1):
        match = re.search(r"(?:it|test)\(['\"](.+?)['\"]\s*,|function\s+(\w+)\s*\(", line)
        if match:
            test = next(v for v in match.groups() if v)
        if re.search(r'\bexpect\(|\bassert\w*\(|->(?:toBe\w*|toHave\w*|toThrow|not->)', line):
            sites.append({'line': n, 'test_or_helper': test, 'expression': line.strip()})
    runtime = []
    for run in runs:
        selected = [c for c in run['cases'] if c['file'] == path]
        if not selected:
            continue
        match = manifests.get(run['revision_manifest'], {}).get(path) == sha(p)
        runtime.append({
            'evidence': run['evidence'], 'command': run['command'],
            'revision_manifest': run['revision_manifest'], 'current_file_hash_matches': match,
            'exit': run['exit'], 'test_ids': [c['id'] for c in selected],
            'assertions': sum(c['assertions'] for c in selected),
            'failures': sum(c['failure'] for c in selected), 'errors': sum(c['error'] for c in selected),
            'skips': sum(c['skip'] for c in selected),
        })
    return {'path': path, 'sha256': sha(p), 'assertion_sites': sites, 'runtime': runtime,
            'boundary': 'Listed assertion expressions and executed IDs only; compound-clause completeness is a separate disposition.'}


def main():
    inventory = read(PLAN / 'artifacts/P5.5-attempt2-source-inventory.json')
    reader_spec = importlib.util.spec_from_file_location('reader', PLAN / 'artifacts/D6-inputs/read-source-row.py')
    reader = importlib.util.module_from_spec(reader_spec)
    reader_spec.loader.exec_module(reader)
    manifests = {'source-manifest.json': read(HERE / 'source-manifest.json')}
    for item in ['P5.7', 'P5.8', 'P5.9', 'P5.10']:
        name = f'artifacts/{item}-validation/' + ('final-revision.json' if item == 'P5.7' else 'revision.json')
        revision = read(PLAN / name)
        manifests[name] = revision.get('files', revision.get('sha256'))
    old_hashes = {}
    for row in inventory['invariants'] + inventory['fsm_acceptance']:
        old_hashes.update(row.get('test_source_sha256', {}))
    manifests['historical-E8-test-hashes'] = old_hashes
    runs = []
    for base, manifest in [(HERE, 'source-manifest.json'),
                           (PLAN / 'artifacts/P5.9-validation', 'artifacts/P5.9-validation/revision.json'),
                           (PLAN / 'artifacts/P5.10-validation', 'artifacts/P5.10-validation/revision.json')]:
        for junit in sorted(base.glob('**/junit.xml')):
            tree = ET.parse(junit)
            result_path = junit.with_name('result.json')
            result = read(result_path) if result_path.is_file() else {}
            module = result.get('module', 'saved-producer-run')
            command = f'TEST_RUN_ID=p5_close_a make test-module MODULE={module} INCLUDE_CONSUMERS=1'
            if base != HERE:
                recorded = [read_command for read_command in
                            (json.loads(line) for line in (base / 'commands.jsonl').read_text().splitlines())
                            if read_command.get('name') == 'module-' + module]
                assert len(recorded) == 1
                record = recorded[0]
                assert record['exit'] == 0
                command = record['command']
                if isinstance(command, list):
                    command = 'TEST_RUN_ID=' + record['TEST_RUN_ID'] + ' ' + shlex.join(command)
            run_manifest = manifest
            if base == HERE and junit.with_name('revision.json').is_file():
                run_manifest = str(junit.with_name('revision.json').relative_to(HERE))
                manifests[run_manifest] = read(junit.with_name('revision.json'))
            cases = []
            for c in tree.iter('testcase'):
                cases.append({'id': c.get('class', c.get('classname', '')) + '::' + c.get('name', ''),
                              'file': junit_source_path(c),
                              'assertions': int(c.get('assertions', 0)),
                              'failure': len(c.findall('failure')), 'error': len(c.findall('error')), 'skip': len(c.findall('skipped'))})
            runs.append({'evidence': str(junit.relative_to(PLAN)), 'sha256': sha(junit),
                         'revision_manifest': run_manifest, 'exit': result.get('exit_code', 0),
                         'command': command,
                         'cases': cases})
    historical_path = PLAN / 'artifacts/P5.5-attempt2-validation.json'
    for run in read(historical_path)['final_module_evidence']:
        cases = [{**c, 'failure': 0, 'error': 0, 'skip': 0} for c in run['test_ids']]
        summary = run['summary']
        assert all(int(summary[k]) == 0 for k in ['failures', 'errors', 'skipped'])
        runs.append({'evidence': 'artifacts/P5.5-attempt2-validation.json#' + run['module'],
                     'sha256': sha(historical_path), 'revision_manifest': 'historical-E8-test-hashes',
                     'exit': 0, 'command': 'Historical E8: TEST_RUN_ID=p5_close_a make test-module MODULE=' + run['module'] + ' INCLUDE_CONSUMERS=1',
                     'cases': cases})
    catalog = ROOT / 'docs/03_Dev/design/processes/SCENARIO_CATALOG.md'
    scenarios = []
    for n, line in enumerate(catalog.read_text().splitlines(), 1):
        if not re.match(r'^\| SC-[A-Z0-9-]*[0-9] ', line):
            continue
        cells = line.strip('|').split('|')
        scenarios.append({'id': re.match(r'\s*(SC-[A-Z0-9-]+)', cells[0])[1],
                          'line': n, 'source': cells[0].strip(), 'action': cells[1].strip(),
                          'effect': cells[2].strip(), 'owner': cells[3].strip(),
                          'named_tests': cells[4].strip(), 'claimed_subset_status': cells[5].strip()})
    owners = {s['id']: s['owner'] for s in scenarios}
    rows = []
    for old in inventory['invariants'] + inventory['fsm_acceptance']:
        inv = old.get('invariant')
        row = reader.read_row(PLAN, inv=inv) if inv else reader.read_row(PLAN, source=old['source'], ac=old['ac'])
        key = f'INV-{inv}' if inv else Path(row['source']).stem.split('_')[0] + '/' + row['ac']
        paths = list(row['test_paths'])
        note = 'Carrier assertions are mapped below. No complete semantic proof of every subclause is claimed; owning P5 behavior acceptance must close the exact source clause before P6.'
        status = 'missing-full-clause-proof'
        producer = None
        if inv in REPAIRS:
            item, finding, extra = REPAIRS[inv]
            paths.extend(extra)
            producer = {'item': item, 'finding': 'findings/' + finding + '#1',
                        'boundary': 'Accepted producer summary §1 and exact current-hash runtime carriers; preserves its explicit limitations.'}
            status = 'accepted-repair-evidence'
            note = 'Historical gap superseded by owning repair; see producer summary for clause, assertion and authority boundaries. Historical E8 stays RED.'
        if inv in [119, 120, 121]:
            paths.append('tests/Feature/Platform/Events/DomainEventsTest.php')
            note = 'E8 empty carrier corrected: rollback/claim/effect, backoff/dead, retained payload, explicit alert/ack/replay assertions exist. Retention/single retry owner and concurrent SQL claim require their own clause proof; do not infer all from duplicate-delivery test.'
        if inv == 120:
            status = 'verified-full-clause'
            note = 'Reviewed InboxDeduplicator::process: insertOrIgnore on the event+consumer unique key precedes handler inside the same DB::transaction. DomainEventsTest asserts claim/effect rollback on failure, duplicate delivery per consumer, recovery after committed effect before ack, and two real concurrent workers waiting on the claim with exactly one committed inbox/effect. This certifies database consumer idempotency; it does not claim exactly-once external transport.'
        if inv == 123:
            paths.extend(['tests/Feature/Platform/Events/EventRegistryIntegrityTest.php', 'tests/Feature/Platform/Events/DomainEventsTest.php'])
        if inv == 48:
            paths.append('tests/Feature/Billing/Gate/CreditGateTest.php')
            status = 'source-implementation-conflict'
            note = 'Source explicitly requires ai_tasks_gate_idx; current gate and behavioral tests deliberately aggregate ai_task_slots. The adapter expires all slots by billing.reservation_ttl_minutes; the source expires only awaiting_confirmation reservations by ai.confirmation_reservation_ttl_hours. Existing admission tests do not prove equivalence of either carrier or TTL predicate. Owner Billing/AiCore must reconcile accepted architecture/source or implement the required indexed carrier; no silent source edit.'
        if inv == 113:
            status = 'not-implemented'
            note = 'Government builder does not derive gia_participants_count/gia_passed_count/certificates_issued_count/certificates_with_honors_count/staff_by_category. Existing idempotency/schema tests do not assert these counts. Government owns repair with Journal and Contingent read contracts; require numerical fixtures, unknown staff category, jurisdiction and period checks before return.'
        if inv == 130:
            paths.append('tests/Feature/Government/MinistryAccessTest.php')
            status = 'partially-implemented'
            note = 'Crisis/student/pending reads have evidence, but MinistrySchoolDashboardReader returns gov data without synchronous AuditPort/read record, and ContingentSnapshotExporter has no actor/read-audit contract. Government+Platform own complete registry enforcement, authorization and audit-failure denial tests. No public export exploit is claimed.'
        if inv == 138:
            status = 'explicit-source-deferred-gap'
            note = 'Content floor has real assertions. Source explicitly names missing separate metadata carrier/key (three-year regime conditional on OQ-1). Metadata key not found. Messenger+Platform and product owner own OQ-1/disposition and W5 return condition; content retention cannot certify metadata. This is repository contract evidence, not current legal advice.'
        if key in ['FSM-01/AC-1', 'FSM-04/AC-1']:
            paths.append('tests/Feature/Notifications/EnrollmentAcceptanceTest.php')
            status = 'verified-full-clause'
            note = 'Real public owner transitions, parent link, persisted school/class state and OutboxRelay-to-parent Enrollment notification asserted; FSM04 additionally preserves parallel school bytes. Explicit in-app fixture; external push/email delivery excluded from this AC proof.'
        if key == 'FSM-09/AC-7':
            status = 'not-implemented-notification-subclause'
            note = 'Conditional promotion/debt state has assertions. PromotionApplied payload contains student/from/to/outcome, and notification routing persists only event_id/event_name: no liquidation deadline delivered to parent. Contingent+Journal+Notifications own deadline-bearing notification contract and real relay test before return; P6 retries cannot repair absent content.'
        if inv == 113:
            paths.append('tests/Feature/Government/ContingentSnapshotCountsTest.php')
        row_evidence = [carrier(p, manifests, runs) for p in sorted(set(paths))]
        rows.append({'id': key, 'source': row['source'],
                     'source_sha256': sha(ROOT / row['source'].split('#')[0]),
                     'requirement': row.get('source_statement', row.get('requirement')),
                     'historical_row_sha256': reader.canonical_sha(row),
                     'scenario_ids': row['scenario_ids'], 'owners': sorted({owners[s] for s in row['scenario_ids']}),
                     'status': status, 'disposition': note, 'producer': producer, 'carriers': row_evidence,
                     'historical_runtime_ids': row.get('runtime_test_ids', []),
                     'historical_runtime_boundary': 'Original E8 revision only; current carrier hashes/runtime are independently listed.'})
        if inv == 120:
            rows[-1]['reviewed_implementation_files'] = [
                {'path': p, 'sha256': sha(ROOT / p)} for p in [
                    'Modules/Platform/src/Infrastructure/Outbox/InboxDeduplicator.php',
                    'tests/Feature/Platform/Events/concurrency-worker.php']]
    for s in scenarios:
        s['source_rows'] = [r['id'] for r in rows if s['id'] in r['scenario_ids']]
        s['whole_source_acceptance'] = 'RED; named subset evidence does not imply complete source-section acceptance'
    test_files = {p: (ROOT / p).read_text() for p in manifests['source-manifest.json']
                  if p.endswith('Test.php') and (p.startswith('tests/') or '/tests/' in p)}
    test_files.update({str(p.relative_to(ROOT)): p.read_text() for p in (ROOT / 'tests').rglob('*Test.php')})
    carrier_index = {c['path']: c for row in rows for c in row['carriers']}
    source_files = list((ROOT / 'docs/03_Dev/design/domains').glob('DP-*.md')) + list((ROOT / 'docs/03_Dev/design/processes').glob('FSM-*.md'))
    for s in scenarios:
        paths = {c['path'] for row in rows if s['id'] in row['scenario_ids'] for c in row['carriers']}
        names = re.findall(r'\b([A-Za-z0-9_]+Test\.php)\b', s['named_tests'])
        paths.update(p for p, contents in test_files.items()
                     if Path(p).name in names or s['id'] in contents)
        s['carrier_paths'] = sorted(paths)
        s['carrier_mapping_boundary'] = 'Exact named files/SC markers plus linked INV/AC carriers. Shared filenames and comments are candidates; no automatic clause certification.'
        for path in paths:
            if path not in carrier_index:
                carrier_index[path] = carrier(path, manifests, runs)
        tokens = re.findall(r'(?:DP|FSM)-\d+', s['source'])
        sources = {str(p.relative_to(ROOT)) for p in source_files if any(p.name.startswith(token + '_') for token in tokens)}
        if 'foundation' in s['source']:
            sources.add(str((PLAN / 'foundation.md').relative_to(ROOT)))
        if 'ACCESS' in s['source'] or 'access' in s['source'].lower():
            sources.add('docs/03_Dev/design/04_ACCESS_MODEL.md')
        if 'INV-' in s['source'] or 'инв.' in s['source']:
            sources.add('docs/03_Dev/Database_Schema (Edufy).md')
        s['source_files'] = [{'path': p, 'sha256': sha(ROOT / p)} for p in sorted(sources)]
    assert len(rows) == 225 and len(scenarios) == len({s['id'] for s in scenarios}) == 105
    if '--final' in sys.argv:
        assert all(s['carrier_paths'] for s in scenarios)
        methods = {'FSM-01/AC-1': 'test_fsm01_ac1_real_activation_delivers_to_the_linked_parent_after_commit',
                   'FSM-04/AC-1': 'test_fsm04_ac1_parent_requested_expulsion_delivers_and_preserves_the_other_school',
                   'INV-120': 'test_two_real_connections_commit_one_inbox_effect_under_concurrent_delivery'}
        for row in rows:
            assert not any(c.get('status') == 'missing-carrier' for c in row['carriers']), row['id']
            if row['id'] in methods:
                assert any(r['current_file_hash_matches'] and r['exit'] == 0
                           and r['failures'] == r['errors'] == r['skips'] == 0
                           and any(methods[row['id']] in test or
                                   test.split('::')[-1].casefold() == methods[row['id']].removeprefix('test_').replace('_', ' ').casefold()
                                   for test in r['test_ids'])
                           for c in row['carriers'] for r in c.get('runtime', [])), row['id']
            if row['producer']:
                assert any(r['current_file_hash_matches'] and r['exit'] == 0 and r['assertions'] > 0
                           and r['failures'] == r['errors'] == r['skips'] == 0
                           and 'P5.5-attempt2-validation' not in r['evidence']
                           for c in row['carriers'] for r in c.get('runtime', [])), row['id']
    for row in rows:
        row['carrier_paths'] = [c['path'] for c in row.pop('carriers')]
    write(HERE / 'clause-ledger.json', {
        'schema': 'edufy-p55-clause-ledger/v1', 'run_id': inventory['run_id'], 'attempt': 2,
        'result': 'RED', 'historical_inventory_sha256': sha(PLAN / 'artifacts/P5.5-attempt2-source-inventory.json'),
        'catalog_sha256': sha(catalog), 'rows': rows, 'scenarios': scenarios, 'test_carriers': carrier_index,
        'counts': {'INV': 139, 'FSM_AC': 86, 'SC': 105},
        'boundary': 'Complete enumeration and conservative assertion/runtime linkage; unresolved compound clauses are explicit acceptance gaps, never falsely certified.'})
    write(HERE / 'run-index.json', [{k: v for k, v in r.items() if k != 'cases'} for r in runs])
    print(json.dumps({'rows': len(rows), 'scenarios': len(scenarios),
                      'status_counts': {s: sum(r['status'] == s for r in rows) for s in sorted({r['status'] for r in rows})}}, ensure_ascii=False))


if __name__ == '__main__':
    main()

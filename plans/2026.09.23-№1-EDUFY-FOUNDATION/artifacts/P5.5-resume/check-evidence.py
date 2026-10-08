"""Read-only structural/revision audit. Success NEVER certifies requirement coverage.

Print compact JSON by default; --write saves audit.json beside this script.
Historical E8 and producer evidence are immutable inputs.
"""
from pathlib import Path
import hashlib
import importlib.util
import json
import re
import subprocess
import sys
import xml.etree.ElementTree as ET

HERE = Path(__file__).resolve().parent
PLAN = HERE.parents[1]
ROOT = PLAN.parents[1]


def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def read(path):
    return json.loads(path.read_text())


def main():
    inventory_path = PLAN / 'artifacts/P5.5-attempt2-source-inventory.json'
    inventory = read(inventory_path)
    reader_path = PLAN / 'artifacts/D6-inputs/read-source-row.py'
    spec = importlib.util.spec_from_file_location('source_reader', reader_path)
    reader = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(reader)
    inv_rows = inventory['invariants']
    ac_rows = inventory['fsm_acceptance']
    assert {r['invariant'] for r in inv_rows} == set(range(1, 140))
    assert len(inv_rows) == 139 and len(ac_rows) == 86
    assert len({(r['source'], r['ac']) for r in ac_rows}) == 86
    for row in inv_rows:
        assert reader.read_row(PLAN, inv=row['invariant']) == row
    for row in ac_rows:
        assert reader.read_row(PLAN, source=row['source'], ac=row['ac']) == row
    catalog_path = ROOT / 'docs/03_Dev/design/processes/SCENARIO_CATALOG.md'
    ids = re.findall(r'^\| (SC-[A-Z0-9-]*[0-9])', catalog_path.read_text(), re.M)
    assert len(ids) == len(set(ids)) == 105
    for row in inv_rows + ac_rows:
        assert set(row['scenario_ids']) <= set(ids)
        assert all((ROOT / p).is_file() for p in row['test_paths'])

    journal = [json.loads(line) for line in (PLAN / 'journal.jsonl').read_text().splitlines()]
    producer_revisions = {}
    producers = {}
    for item in ['P5.7', 'P5.8', 'P5.9', 'P5.10']:
        folder = PLAN / f'artifacts/{item}-validation'
        revision_path = folder / ('final-revision.json' if item == 'P5.7' else 'revision.json')
        revision = read(revision_path)
        files = revision.get('files', revision.get('sha256'))
        assert files
        producer_revisions[item] = files
        validation = read(folder / 'validation.json')
        assert validation['status'].lower() == 'green'
        terminal = [r for r in journal if r.get('item_id') == item and r.get('result') == 'closed-green'][-1]
        checks = validation.get('checks', validation.get('required_commands', []))
        assert all(r['exit'] == 0 for r in checks)
        producers[item] = {
            'terminal_run_id': terminal['run_id'],
            'validation': str((folder / 'validation.json').relative_to(PLAN)),
            'validation_sha256': sha(folder / 'validation.json'),
            'revision': str(revision_path.relative_to(PLAN)),
            'revision_sha256': sha(revision_path),
            'manifest_count': len(files),
            'drift': [p for p, h in files.items() if not (ROOT / p).is_file() or sha(ROOT / p) != h],
        }
    for item, producer in producers.items():
        producer['later_manifest_matches'] = {
            p: [later for later, files in producer_revisions.items()
                if int(later.split('.')[1]) > int(item.split('.')[1])
                and files.get(p) == sha(ROOT / p)]
            for p in producer['drift'] if (ROOT / p).is_file()
        }
    assert not producers['P5.9']['drift'] and not producers['P5.10']['drift']
    # These are revision observations, not automatic transitive validation.
    assert set(producers['P5.7']['drift']) == {
        'Modules/Identity/src/Application/Consents/AppendOnlyConsentService.php',
        'Modules/Identity/src/IdentityServiceProvider.php',
    }
    assert producers['P5.8']['drift'] == ['Modules/Contingent/src/Infrastructure/StudentEducationLifecycleReader.php']
    assert all(matches == ['P5.9'] for item in ['P5.7', 'P5.8']
               for matches in producers[item]['later_manifest_matches'].values())

    class_names = [
        'ConsentRevocationReviewTest', 'ConsentExclusionReviewTest', 'PendingSnapshotAccessTest',
        'FinalizedStatementTest', 'AcademicArchiveLifecycleTest', 'CanonicalAccountTest',
        'CanonicalAccountConcurrencyTest', 'AttestationTest', 'ContingentDocumentsTest',
        'EnrollmentOrderContractTest',
    ]
    modules = {}
    for module in ['Identity', 'Journal', 'Contingent']:
        path = PLAN / f'artifacts/P5.9-validation/module-{module}-evidence/junit.xml'
        tree = ET.parse(path)
        assert not any(list(tree.iter(tag)) for tag in ['failure', 'error', 'skipped'])
        cases = list(tree.iter('testcase'))
        result = read(path.with_name('result.json'))
        assert len(cases) == result['test_ids'] and len(cases) > 0
        modules[module] = {
            'evidence': str(path.relative_to(PLAN)), 'sha256': sha(path),
            'tests': len(cases), 'assertions': sum(int(c.get('assertions', 0)) for c in cases),
            'failures': 0, 'errors': 0, 'skips': 0,
            'repair_test_ids': {name: [c.get('class', c.get('classname', '')) + '::' + c.get('name', '')
                for c in cases if name in c.get('class', c.get('classname', ''))]
                for name in class_names},
        }
    assert [len(modules['Identity']['repair_test_ids'][name]) for name in class_names[:4]] == [1, 4, 3, 6]
    historical_test_hashes = {}
    for row in inv_rows + ac_rows:
        historical_test_hashes.update(row.get('test_source_sha256', {}))
    changed_tests = [p for p, h in historical_test_hashes.items() if sha(ROOT / p) != h]
    report = {
        'schema': 'edufy-p55-resume-evidence-audit/v1',
        'run_id': inventory['run_id'], 'attempt': 2,
        'head': subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True).strip(),
        'historical_inventory_sha256': sha(inventory_path), 'catalog_sha256': sha(catalog_path),
        'counts': {'scenarios': len(ids), 'invariants': len(inv_rows), 'fsm_acceptance': len(ac_rows)},
        'producer_evidence': producers, 'later_module_evidence': modules,
        'historical_test_files_changed': changed_tests,
        'current_test_sha256': {p: sha(ROOT / p) for p in sorted(historical_test_hashes)},
        'requirement_coverage': 'NOT_CERTIFIED; E8 compound-clause gaps remain pending explicit reconciliation',
        'new_application_test_runs': 0,
        'scope': 'Historical integrity and selected producer evidence only; not full source/production revision certification.',
    }
    if '--write' in sys.argv:
        (HERE / 'audit.json').write_text(json.dumps(report, ensure_ascii=False, indent=2) + '\n')
    print(json.dumps({
        'structural_checks': 'PASS', 'counts': report['counts'],
        'producer_drift_counts': {p: len(v['drift']) for p, v in producers.items()},
        'later_identity_tests': modules['Identity']['tests'],
        'historical_test_files_changed': len(changed_tests),
        'requirement_coverage': report['requirement_coverage'],
        'new_application_test_runs': 0,
    }, ensure_ascii=False))


if __name__ == '__main__':
    main()

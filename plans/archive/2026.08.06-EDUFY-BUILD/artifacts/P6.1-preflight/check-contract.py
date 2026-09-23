"""Проверка конкретных противоречий 2026.08.06-EDUFY-BUILD P6.1; без writes/boot/DDL."""
from pathlib import Path
import json
import sys

repo = Path(__file__).resolve().parents[4]
spec = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else repo / 'plans/2026.08.06-EDUFY-BUILD/phases/P6/P6.1.md'
text = spec.read_text()
files = text.split('**Files:**', 1)[1].split('**Required Reads:**', 1)[0]
required_paths = [
    'Modules/Contingent/src/Domain/Models/StudentTransfer.php',
    'Modules/Contingent/src/Infrastructure/Enrollment/EnrollmentWriteGuard.php',
    'Modules/Contingent/src/Application/Enrollment/ActivateEnrollment.php',
    'Modules/Contingent/src/Application/Enrollment/EnrollmentWriter.php',
    'Modules/Contingent/resources/events-registry.json',
    'Modules/Platform/src/Infrastructure/Tenancy/TenantSqlGuard.php',
]
issues = [{'kind': 'missing-file', 'path': path} for path in required_paths if path not in files]
if 'tests/Arch/TenantScopeTest.php' in files and not (repo / 'tests/Arch/TenantScopeTest.php').exists():
    issues.append({'kind': 'stale-test-path', 'actual': 'tests/Arch/TenantScopeCoverageTest.php'})
if 'сколько из них вызываются хотя бы одним ребром' in text:
    issues.append({'kind': 'acceptance-scope-conflict', 'evidence': 'P6.1 excludes process machines P6.3–P6.6 but requires their callers before GREEN.'})
if 'поддержка носителей без status' not in text:
    issues.append({'kind': 'runtime-contract-gap', 'evidence': 'NamedStateMachine.fire uses subject.status and writeStatus; leave episodes/form/relocation have other or derived state.'})
print(json.dumps({'result': 'red' if issues else 'green', 'spec': str(spec.relative_to(repo)), 'issues': issues}, ensure_ascii=False, indent=2))
sys.exit(bool(issues))

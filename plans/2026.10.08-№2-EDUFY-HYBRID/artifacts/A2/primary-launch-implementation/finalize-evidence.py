#!/usr/bin/env python3
import hashlib
import json
import re
import shutil
import subprocess
from pathlib import Path
ROOT = Path('/home/vostrikov/projects/edufy')
SCRATCH = ROOT / 'storage/hybrid/primary-launch-implementation'
OUT = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/primary-launch-implementation'
def sha(data): return hashlib.sha256(data).hexdigest()
def read(path): return json.loads(Path(path).read_bytes())
def copy_tree(source, destination):
    destination.mkdir(parents=True, exist_ok=True)
    for p in source.iterdir():
        if p.is_file(): shutil.copyfile(p, destination / p.name)
for directory in ['native-audit', 'native-hash-inspection', 'ast-prefix']:
    copy_tree(SCRATCH / directory, OUT / directory)
actuals = []
for directory in sorted(SCRATCH.glob('test-primary-*')):
    if (directory / 'actual-launch.json').exists():
        copy_tree(directory, OUT / 'primary-runs' / directory.name)
        actuals.append(read(directory / 'actual-launch.json'))
final = next(x for x in reversed(actuals) if x['startup_audit_sha256'] == sha((ROOT / 'architecture/authority/php-cli-startup-v1.json').read_bytes()))
suite_counts = {}
for name in ['tests', 'tests-bound-role', 'tests-final', 'callbacks', 'symbols', 'coverage', 'staged', 'staged-framework', 'staged-framework-allowed']:
    stderr = SCRATCH / (name + '.stderr')
    if not stderr.exists(): continue
    text = stderr.read_text()
    matches = re.findall(r'Ran (\d+) tests', text)
    suite_counts[name] = {'tests': int(matches[-1]) if matches else None, 'passed': '\nOK' in text,
                         'stderr_sha256': sha(stderr.read_bytes())}
    for stream in ['stdout', 'stderr']:
        source = SCRATCH / (name + '.' + stream)
        if source.exists(): shutil.copyfile(source, OUT / source.name)
tools = ['scripts/hybrid/artifacts.py', 'scripts/hybrid/source-coverage.py', 'scripts/hybrid/source-scan.php',
         'scripts/hybrid/source-symbols.php', 'scripts/hybrid/primary-launch.py', 'scripts/hybrid/launches.schema.json',
         'scripts/hybrid/source-load-state.php', 'scripts/hybrid/test-source-load-order.py',
         'tests/Architecture/Runtime/SourceCoverage/internal-symbols.php',
         'tests/Architecture/Runtime/SourceCoverage/entrypoint-runner.php',
         'architecture/manifests/launches.json', 'architecture/authority/php-cli-startup-v1.json']
hashes = {p: sha((ROOT / p).read_bytes()) for p in tools}
assert hashes['tests/Architecture/Runtime/SourceCoverage/internal-symbols.php'] == '8d3ef3bda791ed5acfed1c74f5f1d9b2836cbe1b1e5da742bd3474ec9f7fc46e'
assert hashes['tests/Architecture/Runtime/SourceCoverage/entrypoint-runner.php'] == 'e79e9ea2fe799f11b6a090f2f111ca2464a8c7a58e0b99e27ef8c9ffca0c47c6'
pins = 'b8ad741f41cf9b648ca96dab173e642fa45d553b'
manifest_bytes = subprocess.check_output(['git', '-C', str(ROOT), 'show', pins + ':architecture/manifests/artifacts.json'])
manifest = json.loads(manifest_bytes)
positive = {record['path']: record['sha256'] for profile in manifest['profiles'].values() for record in profile['source_files']}
assert len(positive) == 1960
tree = SCRATCH / 'learning-cold'
artifact = read(tree / 'artifact.json')
source = read(tree / 'runtime/source.json')
declared = {p['path']: p for p in source['source_files']}
foreign = [path for path in artifact['files'] if path.startswith('Modules/')
           and path.split('/')[1] not in source['modules'] and declared.get(path, {}).get('kind') != 'contract']
assert foreign == []
raw = read(SCRATCH / 'ast-prefix/result.json')
site = raw['sites']['fb16c90c2392eba7a6f027f599c2d740111609dcfb2631e3a51705f688f14fb3']
assert site['path'] == 'artisan' and site['byte_span'] == [242, 265]
receipt = {'schema_version': 1, 'status': 'implementation_ready_independent_LA_review_pending',
    'source_revision': '8f5a6e22fe289976da6ed5d589db5a8cce4fa0f8', 'positive_input_revision': pins,
    'positive_unique_paths': len(positive), 'full_positive_manifest_sha256': sha(manifest_bytes),
    'owner_files': len(artifact['files']), 'owner_packages': len(read(tree / 'runtime/packages.json')['packages']),
    'foreign_business_files': foreign, 'artifact_schema': artifact['schema_version'],
    'artifact_sha256': sha((tree / 'artifact.json').read_bytes()), 'source_tools_sha256': hashes,
    'suites': suite_counts, 'final_actual_primary': final, 'actual_primary_receipts': actuals,
    'native_guard_reason': {'expected': 'Runtime/process does not match the artifact.', 'sole_failing_predicate': 'artifact.schema_version=0',
        'artifact_runtime': artifact['runtime'], 'allowed_processes': artifact['allowed_processes'],
        'actual_environment_runtime': 'learning', 'actual_environment_process': 'console'},
    'offline_source_site': site, 'offline_source_site_id': 'fb16c90c2392eba7a6f027f599c2d740111609dcfb2631e3a51705f688f14fb3',
    'accepted_contextual_positives': 0, 'accepted_owner_boots': 0, 'accepted_LA_values': False,
    'effects_limits': ['LARAVEL_START define/microtime and function registration are admitted prefix effects.',
        'Preflight reads artifact.json then throws before Composer or Laravel bootstrap.',
        'No source mutation; network none; no DB or credentials. Arbitrary native I/O is not universally instrumented.'],
    'pending': ['Independent actual LA-1/LA-2 values/controller review', 'Native built-in/shared module source/build binding',
                'External committed launch revision and reviewed startup allowlist', 'Common verified_build_subject hook review and root lease',
                'Separate contextual source and all-process coverage/HTTP startup contract'],
    'cleanup': 'Every created primary/native diagnostic container has exact ID cleanup receipt; no global Docker inspection.'}
(OUT / 'implementation-receipt.json').write_text(json.dumps(receipt, sort_keys=True, ensure_ascii=False, indent=2) + '\n')
print(json.dumps({'receipt': str((OUT / 'implementation-receipt.json').relative_to(ROOT)), 'suites': suite_counts,
                  'final_container': final['container_id'], 'final_exit': final['exit'], 'source_tools_sha256': hashes}, indent=2))

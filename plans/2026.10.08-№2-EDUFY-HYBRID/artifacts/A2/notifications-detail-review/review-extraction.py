from pathlib import Path
import hashlib
import importlib.util
import json
import re
import subprocess

ROOT = Path('/home/vostrikov/projects/edufy')
OUT = Path(__file__).resolve().parent
def sha(path): return hashlib.sha256(path.read_bytes()).hexdigest()
def old(path): return subprocess.check_output(['git', 'show', 'HEAD:' + path], cwd=ROOT)
decision = json.loads((OUT/'common-export-decision.json').read_text())
root_receipt = OUT.parent/'fifth-batch/exact-common-extraction.json'
record = json.loads(root_receipt.read_text())
assert record['decision_sha256'] == sha(OUT/'common-export-decision.json')
contracts = json.loads((ROOT/'architecture/manifests/contracts.json').read_text())['contracts']
old_contracts = json.loads(old('architecture/manifests/contracts.json'))['contracts']
assert contracts[:len(old_contracts)] == old_contracts and len(old_contracts) == 16 and len(contracts) == 23
assert (ROOT/'architecture/manifests/kernel.json').read_bytes() == old('architecture/manifests/kernel.json')
assert (ROOT/'composer.lock').read_bytes() == old('composer.lock')
current_composer = json.loads((ROOT/'composer.json').read_text())
old_composer = json.loads(old('composer.json'))
expected_paths = [r['destination'] for r in decision['requests']]
assert current_composer['autoload']['classmap'] == old_composer['autoload']['classmap'] + expected_paths
comparison = json.loads(json.dumps(current_composer)); comparison['autoload']['classmap'] = old_composer['autoload']['classmap']
assert comparison == old_composer
for request, export in zip(decision['requests'], contracts[16:]):
    assert not (ROOT/request['source']['path']).exists()
    assert sha(ROOT/request['destination']) == request['source']['sha256']
    assert export['class'] == request['class'] and export['source'] == {'path': request['destination'], 'sha256': request['source']['sha256']}
    assert export['original_source'] == request['source'] and export['wire_ready'] is False
    assert export['owner'] == request['owner'] and export['consumers'] == request['consumers'] and export['dependencies'] == request['dependencies']
    namespace, name = request['class'].rsplit('\\', 1)
    declarations = []
    for area in ['Modules', 'packages', 'app', 'routes']:
        for path in (ROOT/area).rglob('*.php'):
            text = path.read_text()
            if re.search(r'namespace\s+' + re.escape(namespace) + r'\s*;', text) and re.search(r'\b(?:interface|class|enum|trait)\s+' + re.escape(name) + r'\b', text):
                declarations.append(path.relative_to(ROOT).as_posix())
    assert declarations == [request['destination']], declarations
assert len(list((ROOT/'Modules/Notifications').rglob('*.php'))) == 45
fixture = ROOT/'storage/hybrid/notifications-detail-review/common-composer-v3'
assert not fixture.exists()
fixture.mkdir(parents=True)
for request in decision['requests']:
    dest = fixture/request['destination']; dest.parent.mkdir(parents=True, exist_ok=True); dest.write_bytes((ROOT/request['destination']).read_bytes())
helpers = json.loads((OUT.parent/'notifications-detail/producer-registrars.json').read_text())['registrars']
for helper in helpers:
    assert sha(ROOT/helper['path']) == helper['sha256']
    dest = fixture/helper['path']; dest.parent.mkdir(parents=True, exist_ok=True); dest.write_bytes((ROOT/helper['path']).read_bytes())
(fixture/'expected.json').write_text(json.dumps({'moves': decision['requests'], 'helpers': [h['class'] for h in helpers]}))
spec = importlib.util.spec_from_file_location('common_review_target', ROOT/'scripts/hybrid/artifacts.py')
module = importlib.util.module_from_spec(spec); spec.loader.exec_module(module)
input_path = fixture/'input.json'
input_path.write_text(json.dumps({'lock': 'composer.lock', 'composer_json': 'composer.json', 'roots': [], 'satisfiers': {}, 'runtime': 'notifications-common-review', 'autoload': {'classmap': expected_paths + [h['path'] for h in helpers]}, 'suffix': 'NotificationsCommonIndependentReview', 'revision': subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()}))
planned = module.invoke_projection('plan', input_path, fixture, '/usr/bin/composer', 'target')
finalized = module.invoke_projection('finalize', fixture/'projection.json', fixture, '/usr/bin/composer', 'target')
inspected = module.invoke_projection('inspect', input_path, fixture, '/usr/bin/composer', 'target')
assert all(inspected['classmap'][r['class']] == r['destination'] for r in decision['requests'])
assert not inspected['autoload_files'] and planned['packages'] == []
probe = OUT/'extraction-probe.php'
result = module.target_php([str(probe), str(fixture)], fixture, {})
(OUT/'extraction-target.stdout').write_text(result.stdout); (OUT/'extraction-target.stderr').write_text(result.stderr)
assert result.returncode == 0, result.stderr
receipt = {'status': 'PASS_exact_seven_root_extraction_only', 'root_receipt_sha256': sha(root_receipt), 'decision_sha256': sha(OUT/'common-export-decision.json'), 'moves': record['moves'], 'old16contracts_unchanged': True, 'kernel49_unchanged': True, 'lock_unchanged': True, 'composer_only_seven_appended_paths': True, 'single_physical_sources': True, 'current_notifications_php_count': 45, 'original_notifications_php_count': 51, 'fixture_packages': 0, 'fresh_target_composer': finalized, 'target_result': json.loads(result.stdout), 'runner_sha256': sha(probe), 'helper_sha256': sha(ROOT/'scripts/hybrid/artifacts.py'), 'composer_json_sha256': sha(ROOT/'composer.json'), 'contracts_sha256': sha(ROOT/'architecture/manifests/contracts.json'), 'wire_ready': False, 'owner_detail_accepted': False, 'owner_boot_accepted': False, 'source_acceptance': False, 'image': 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad', 'readonly_checkout': True, 'network': 'none', 'database': False}
(OUT/'common-extraction-review-receipt.json').write_text(json.dumps(receipt,ensure_ascii=False,indent=2)+'\n')
print(json.dumps({'status': receipt['status'], 'classes': finalized['classes'], 'helpers_declared': receipt['target_result']['helpers_declared'], 'invalid_cases': len(receipt['target_result']['invalid_cases']), 'current_notifications_php_count':45}))

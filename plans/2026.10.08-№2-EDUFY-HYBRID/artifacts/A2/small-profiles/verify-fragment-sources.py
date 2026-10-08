from pathlib import Path
import hashlib
import json

ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
fragments = [
    ROOT / 'architecture/composition/learning.json',
    ROOT / 'architecture/composition/public.json',
    ROOT / 'architecture/composition/admin.json',
]
registrations = {
    item['id'] for item in json.loads((ROOT / 'architecture/manifests/registrations.json').read_text())['registrations']
}
checks = []
for fragment_path in fragments:
    fragment = json.loads(fragment_path.read_text())
    for record in fragment['records']:
        source = record['source']
        path = ROOT / source['path']
        digest = hashlib.sha256(path.read_bytes()).hexdigest()
        if digest != source['sha256']:
            raise SystemExit(f"source hash mismatch: {record['id']} {source['path']}")
        if 'line' in source and source['line'] > len(path.read_text().splitlines()):
            raise SystemExit(f"source line out of range: {record['id']}")
        for registration_id in record['a1_ids']:
            if registration_id not in registrations:
                raise SystemExit(f"unknown A1 registration id: {record['id']} {registration_id}")
        for callback in record.get('callbacks', {}).values():
            callback_path = ROOT / callback['path']
            callback_hash = hashlib.sha256(callback_path.read_bytes()).hexdigest()
            if callback_hash != callback['sha256'] or callback['line'] > len(callback_path.read_text().splitlines()):
                raise SystemExit(f"callback source mismatch: {record['id']}")
        if record.get('capability') is not None and record['capability'] not in fragment.get('capabilities', {}):
            raise SystemExit(f"unknown fragment capability: {record['id']}")
        checks.append({'fragment': fragment_path.relative_to(ROOT).as_posix(), 'record': record['id'], 'source_sha256': digest})

stage = json.loads((OUT / 'probe-tree-receipt.json').read_text())
for module in ['Tutoring', 'Showcase']:
    for source in (ROOT / 'Modules' / module).rglob('*.php'):
        if 'tests' in source.relative_to(ROOT / 'Modules' / module).parts:
            continue
        relative = source.relative_to(ROOT).as_posix()
        staged_hash = stage['files'].get(relative)
        current_hash = hashlib.sha256(source.read_bytes()).hexdigest()
        if staged_hash != current_hash:
            raise SystemExit(f"stage source mismatch: {relative}")

result = {'status': 'fragment_source_and_a1_links_match', 'records_checked': checks,
          'all_owner_php_sources_match_staged_tree': True, 'source_statuses_changed': False}
(OUT / 'fragment-source-checks.json').write_text(json.dumps(result, ensure_ascii=False, indent=2) + '\n')
print(json.dumps({'status': result['status'], 'records': len(checks)}))

"""Academy planning evidence only: no PHP autoload, database or network."""
from pathlib import Path
import hashlib
import json
import re
import subprocess

ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
assert ROOT == Path('/home/vostrikov/projects/edufy')

def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()

def write(name, value):
    (OUT / name).write_text(json.dumps(value, ensure_ascii=False, indent=2) + '\n')

files = []
for path in sorted((ROOT / 'Modules/Clubs').rglob('*.php')):
    text = path.read_text()
    files.append({'path': str(path.relative_to(ROOT)), 'sha256': sha(path),
                  'bytes': path.stat().st_size,
                  'imports_lexical_only': re.findall(r'^use ([^;]+);', text, re.M),
                  'constructor_present': 'function __construct' in text})
write('source-inventory.json', {'status': 'planning_inventory_not_AST_acceptance',
    'git_head': subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True).strip(),
    'files': files, 'php_count': len(files), 'provider_invocation': 'not_run',
    'fragment_sha256': sha(ROOT / 'architecture/composition/academy.json'),
    'lock_sha256': sha(ROOT / 'composer.lock')})

for name, path, key in [('registrations','architecture/manifests/registrations.json','registrations'),
                        ('code','architecture/ledger/code-links.json','links'),
                        ('data','architecture/ledger/data-links.json','links')]:
    selected = [r for r in json.loads((ROOT / path).read_text())[key]
                if r.get('consumer_module') == 'Clubs' or r.get('source', {}).get('path', '').startswith('Modules/Clubs/')]
    write('a1-' + name + '.json', {'status': 'own_A1_candidates_not_runtime_allowlist',
        'input': path, 'input_sha256': sha(ROOT / path), 'count': len(selected), 'records': selected})

paths = ['Modules/Notifications/src/Contracts/' + x + '.php' for x in
         ['CategoryRegistrar','CategoryRegistry','CategoryDefinition','CategoryKey','NotificationChannel','NotificationCategory']]
write('declaration-gap.json', {'status': 'exact_candidate_not_export_authorization', 'wire_ready': False,
    'reason': 'RegisterCategories implements CategoryRegistrar; full declaration tree must be reviewed by Notifications owner/root',
    'consumer': {'path': 'Modules/Clubs/src/Infrastructure/Notifications/RegisterCategories.php',
                 'sha256': sha(ROOT / 'Modules/Clubs/src/Infrastructure/Notifications/RegisterCategories.php'),
                 'declaration_edge': 'implements Notifications\\Contracts\\CategoryRegistrar',
                 'execution': 'register(CategoryRegistry) constructs CategoryDefinition/CategoryKey/NotificationChannel, then calls registry register; unavailable before execution'},
    'transitive_dependencies': {
        'Notifications\\Contracts\\CategoryRegistrar': ['Notifications\\Contracts\\CategoryRegistry'],
        'Notifications\\Contracts\\CategoryRegistry': ['Notifications\\Contracts\\CategoryDefinition', 'Notifications\\Contracts\\CategoryKey', 'Notifications\\Contracts\\NotificationCategory'],
        'Notifications\\Contracts\\CategoryDefinition': ['Notifications\\Contracts\\CategoryKey', 'Notifications\\Contracts\\NotificationChannel'],
        'Notifications\\Contracts\\CategoryKey': [],
        'Notifications\\Contracts\\NotificationChannel': [],
        'Notifications\\Contracts\\NotificationCategory': []},
    'classification': 'two interfaces, two immutable value declarations with pure validation, two enums; no registry implementation or provider',
    'files': [{'path': p, 'sha256': sha(ROOT / p), 'source': (ROOT / p).read_text()} for p in paths]})
print(json.dumps({'php_count': len(files), 'counts': {name: json.loads((OUT / ('a1-' + name + '.json')).read_text())['count'] for name in ['registrations','code','data']}}))

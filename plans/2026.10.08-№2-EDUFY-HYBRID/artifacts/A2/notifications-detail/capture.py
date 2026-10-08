"""Read-only Notifications planning inventory; no autoload, DB or network."""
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
for path in sorted((ROOT / 'Modules/Notifications').rglob('*.php')):
    source = path.read_text()
    files.append({'path': path.relative_to(ROOT).as_posix(), 'sha256': sha(path),
                  'bytes': path.stat().st_size,
                  'imports_lexical_only': re.findall(r'^use ([^;]+);', source, re.M),
                  'methods_lexical_only': re.findall(r'function\s+(\w+)\s*\(', source),
                  'constructor_present': 'function __construct' in source})
write('source-inventory.json', {'status': 'planning_inventory_not_AST_acceptance',
    'git_head': subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True).strip(),
    'files': files, 'php_count': len(files), 'provider_invocation': 'not_run',
    'fragment_sha256': sha(ROOT / 'architecture/composition/notifications.json'),
    'lock_sha256': sha(ROOT / 'composer.lock')})

for name, path, key in [('registrations', 'architecture/manifests/registrations.json', 'registrations'),
                        ('code', 'architecture/ledger/code-links.json', 'links'),
                        ('data', 'architecture/ledger/data-links.json', 'links')]:
    selected = [r for r in json.loads((ROOT / path).read_text())[key]
                if r.get('consumer_module') == 'Notifications' or r.get('source', {}).get('path', '').startswith('Modules/Notifications/')]
    write('a1-' + name + '.json', {'status': 'own_A1_candidates_not_runtime_allowlist',
        'input': path, 'input_sha256': sha(ROOT / path), 'count': len(selected), 'records': selected})

names = ['CategoryRegistrar', 'CategoryRegistry', 'CategoryDefinition', 'CategoryKey', 'NotificationCategory', 'NotificationChannel']
dependencies = {'CategoryRegistrar': ['CategoryRegistry'],
    'CategoryRegistry': ['CategoryDefinition', 'CategoryKey', 'NotificationCategory'],
    'CategoryDefinition': ['CategoryKey', 'NotificationChannel'],
    'CategoryKey': [], 'NotificationCategory': [], 'NotificationChannel': []}
consumers = {n: [] for n in names}
module_profiles = {m: p['id'] for p in json.loads((ROOT / 'architecture/manifests/profiles.json').read_text())['profiles'] for m in p['modules']}
for area in ['Modules', 'app', 'packages', 'routes', 'tests']:
    for path in sorted((ROOT / area).rglob('*.php')):
        source = path.read_text()
        for name in names:
            sites = [{'line': i, 'text': line.strip()} for i, line in enumerate(source.splitlines(), 1)
                     if ('Notifications\\Contracts\\' + name) in line]
            if sites:
                rel = path.relative_to(ROOT).as_posix()
                module = path.relative_to(ROOT).parts[1] if area == 'Modules' else None
                consumers[name].append({'path': rel, 'sha256': sha(path), 'module': module,
                    'runtime': module_profiles.get(module), 'test_only': area == 'tests', 'lexical_sites': sites})
requests = []
for name in names:
    path = ROOT / ('Modules/Notifications/src/Contracts/' + name + '.php')
    requests.append({'class': 'Notifications\\Contracts\\' + name, 'owner': 'notifications',
        'source': {'path': path.relative_to(ROOT).as_posix(), 'sha256': sha(path)},
        'destination': 'packages/contracts/notifications/src/' + name + '.php',
        'kind': 'interface' if name in names[:2] else 'enum' if name in names[4:] else 'readonly_value_with_pure_validation',
        'dependencies': ['Notifications\\Contracts\\' + x for x in dependencies[name]],
        'source_bytes': path.stat().st_size, 'wire_ready': False,
        'consumer_sites': consumers[name]})
path = ROOT / 'Modules/Contingent/src/Contracts/TransferNotifier.php'
requests.append({'class': 'Contingent\\Contracts\\TransferNotifier', 'owner': 'school',
    'source': {'path': path.relative_to(ROOT).as_posix(), 'sha256': sha(path)},
    'destination': 'packages/contracts/school/src/TransferNotifier.php', 'kind': 'interface',
    'dependencies': [], 'source_bytes': path.stat().st_size, 'wire_ready': False,
    'consumers': ['school', 'notifications'],
    'consumer_paths': ['Modules/Notifications/src/Application/Notify.php',
        'Modules/Notifications/src/Infrastructure/TransferNotifier.php',
        'Modules/Notifications/src/NotificationsServiceProvider.php',
        'Modules/Contingent/src/Application/Transfer/TransferProcessHandler.php']})
requests[-1]['consumer_sources'] = [
    {'path': path, 'sha256': sha(ROOT / path)} for path in requests[-1]['consumer_paths']]
closure_consumers = sorted({site['runtime'] for name in names for site in consumers[name] if site.get('runtime')})
for request in requests[:6]:
    request['consumers_including_signature_closure'] = closure_consumers
write('common-dependency-request.json', {'status': 'requires_separate_peer_review_and_root_grant',
    'root_only_mutation': True, 'wire_ready': False, 'byte_identical_single_source_required': True,
    'notification_closure_count': 6, 'additional_reverse_port_count': 1,
    'builtins': ['string', 'bool', 'array', 'void', 'InvalidArgumentException', 'preg_match', 'in_array'],
    'excluded': ['DatabaseCategoryRegistry', 'RegisterModuleCategories', 'ModuleIdentity', 'TrustedNotificationProducer',
        'NotificationBus', 'NotificationProducer', 'ModuleCatalog', 'DataLifecycleRegistry', 'PartitionRetentionPort'],
    'requests': requests})

# Record exact finite foreign-contract constructor/resolver inputs; these are
# planning candidates, not grants to resolve any of their classes.
foreign = []
for record in files:
    if not record['path'].startswith('Modules/Notifications/src/'):
        continue
    for symbol in record['imports_lexical_only']:
        if symbol.split('\\', 1)[0] in ['Identity', 'Journal', 'Clubs', 'Contingent', 'Platform']:
            foreign.append({'path': record['path'], 'sha256': record['sha256'], 'import': symbol})
write('foreign-inputs.json', {'status': 'lexical_candidates_require_per_site_classification', 'inputs': foreign})

registrars = []
for path in sorted((ROOT / 'Modules').glob('*/src/Infrastructure/Notifications/RegisterCategories.php')):
    source = path.read_text()
    registrars.append({'path': path.relative_to(ROOT).as_posix(), 'sha256': sha(path),
        'class': re.search(r'namespace ([^;]+);', source).group(1) + '\\RegisterCategories',
        'runtime': module_profiles[path.relative_to(ROOT).parts[1]],
        'category_keys': re.findall(r"new CategoryKey\('([^']+)'\)", source),
        'executed': False})
write('producer-registrars.json', {'status': 'source_inspection_not_registration_execution',
    'count': len(registrars), 'registrars': registrars,
    'notifications_owned_registrar_exists': False,
    'invocation_source': 'Modules/Notifications/database/migrations/2026_09_27_160020_create_ntf_categories_table.php'})
write('routing-summary.json', {'status': 'lexical_configuration_not_event_registration',
    'path': 'Modules/Notifications/resources/event-routing.php',
    'sha256': sha(ROOT / 'Modules/Notifications/resources/event-routing.php'),
    'events': re.findall(r"^    '([^']+)' =>", (ROOT / 'Modules/Notifications/resources/event-routing.php').read_text(), re.M),
    'registry': json.loads((ROOT / 'Modules/Notifications/resources/events-registry.json').read_text())})
print(json.dumps({'php_count': len(files), 'registrars': len(registrars),
    'counts': {name: json.loads((OUT / ('a1-' + name + '.json')).read_text())['count'] for name in ['registrations', 'code', 'data']}}))

"""Planning evidence only: exact bytes and A1 candidates, no PHP/autoload/DB."""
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
for path in sorted((ROOT / 'Modules/Government').rglob('*.php')):
    source = path.read_text()
    files.append({'path': path.relative_to(ROOT).as_posix(), 'sha256': sha(path),
                  'bytes': path.stat().st_size,
                  'imports_lexical_only': re.findall(r'^use ([^;]+);', source, re.M),
                  'constructor_present': 'function __construct' in source})
write('detail-source-inventory.json', {'status': 'planning_inventory_not_ast_site_coverage',
    'git_head': subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True).strip(),
    'files': files, 'php_count': len(files), 'provider_invocation': 'not_run',
    'source_gate': 'pending', 'lock_sha256': sha(ROOT / 'composer.lock'),
    'fragment_sha256': sha(ROOT / 'architecture/composition/government.json')})

registrations = json.loads((ROOT / 'architecture/manifests/registrations.json').read_text())['registrations']
government = [r for r in registrations if r.get('consumer_module') == 'Government']
write('detail-a1-candidates.json', {'status': 'all_government_A1_candidates_not_activation_allowlist',
    'source_manifest_sha256': sha(ROOT / 'architecture/manifests/registrations.json'),
    'count': len(government), 'registrations': government})

groups = {
    'territory_exact_two_declarations_required_for_local_reader': [
        'Modules/SchoolOrg/src/Contracts/TerritoryReader.php',
        'Modules/SchoolOrg/src/Contracts/TerritorySelection.php'],
    'files_visibility_exact_five_declarations_move_proposed': [
        'Modules/Files/src/Contracts/AttachableVisibility.php', 'Modules/Files/src/Contracts/FileData.php',
        'Modules/Files/src/Contracts/AttachmentKind.php', 'Modules/Files/src/Contracts/ScanStatus.php',
        'Modules/Files/src/Contracts/FileVisibility.php'],
    'notification_declaration_conditional_closure_no_export_requested_now': [
        'Modules/Notifications/src/Contracts/CategoryRegistrar.php',
        'Modules/Notifications/src/Contracts/CategoryRegistry.php',
        'Modules/Notifications/src/Contracts/CategoryDefinition.php',
        'Modules/Notifications/src/Contracts/CategoryKey.php',
        'Modules/Notifications/src/Contracts/NotificationChannel.php',
        'Modules/Notifications/src/Contracts/NotificationCategory.php'],
    'generic_purge_trait_exact_kernel_move_proposal': [
        'Modules/Platform/src/Infrastructure/Lifecycle/Concerns/PurgesRowsByRetentionDays.php'],
}
write('detail-declaration-dependencies.json', {'status': 'candidate_exact_bytes_not_export_authorization',
    'wire_ready': False, 'groups': {group: [{'path': p, 'sha256': sha(ROOT / p),
        'source': (ROOT / p).read_text()} for p in paths] for group, paths in groups.items()}})

names = ['TerritoryReader', 'TerritorySelection', 'AttachableVisibility', 'FileData',
         'AttachmentKind', 'ScanStatus', 'FileVisibility', 'PurgesRowsByRetentionDays']
sites = {name: [] for name in names}
for folder in ['Modules', 'app', 'packages', 'config', 'routes']:
    for path in sorted((ROOT / folder).rglob('*.php')):
        for line, value in enumerate(path.read_text().splitlines(), 1):
            for name in names:
                if re.search(r'(?<![A-Za-z0-9_])' + name + r'(?![A-Za-z0-9_])', value):
                    sites[name].append({'path': path.relative_to(ROOT).as_posix(),
                        'line': line, 'source_sha256': sha(path), 'text': value,
                        'test': 'tests' in path.parts})
write('detail-declaration-consumer-sites.json', {'status': 'lexical_all_matching_lines_not_AST_authority',
    'scope': ['Modules', 'app', 'packages', 'config', 'routes'], 'sites': sites})

exports = []
territory = ['TerritoryReader', 'TerritorySelection']
file_names = ['AttachableVisibility', 'FileData', 'AttachmentKind', 'ScanStatus', 'FileVisibility']
for owner, module, names in [('government', 'SchoolOrg', territory), ('files', 'Files', file_names)]:
    for name in names:
        original = f'Modules/{module}/src/Contracts/{name}.php'
        destination = f'packages/contracts/{owner}/src/{name}.php'
        class_name = f'{module}\\Contracts\\{name}'
        deps = {'TerritoryReader': ['SchoolOrg\\Contracts\\TerritorySelection'],
                'AttachableVisibility': ['Files\\Contracts\\FileData'],
                'FileData': ['Files\\Contracts\\AttachmentKind', 'Files\\Contracts\\ScanStatus',
                             'Files\\Contracts\\FileVisibility']}.get(name, [])
        consumers = ['government', 'school'] if owner == 'government' else [
            'academy', 'commerce', 'files', 'government', 'moderation', 'school']
        kind = 'owner_local_compatibility_port' if name.endswith('Reader') or name == 'AttachableVisibility' else (
            'owner_local_compatibility_enum' if name in ['AttachmentKind', 'ScanStatus', 'FileVisibility'] else 'owner_local_compatibility_dto')
        exports.append({'class': class_name, 'source': {'path': destination, 'sha256': sha(ROOT/original)},
            'original_source': {'path': original, 'sha256': sha(ROOT/original)}, 'owner': owner,
            'version': 1, 'consumers': consumers, 'dependencies': deps, 'kind': kind,
            'wire_ready': False, 'execution_state': 'C2_geography_reference_protocol_pending' if owner == 'government' else 'B3_files_capability_protocol_pending',
            'review': 'plans/2026.10.08-№2-EDUFY-HYBRID/execution/A2-government-detail-review.md',
            'proposed_only': True})
trait_original = 'Modules/Platform/src/Infrastructure/Lifecycle/Concerns/PurgesRowsByRetentionDays.php'
trait_destination = 'packages/kernel/src/Platform/Infrastructure/Lifecycle/Concerns/PurgesRowsByRetentionDays.php'
trait = {'class': 'Platform\\Infrastructure\\Lifecycle\\Concerns\\PurgesRowsByRetentionDays',
    'source': {'path': trait_destination, 'line': 1, 'sha256': sha(ROOT/trait_original)},
    'original_source': {'path': trait_original, 'line': 1, 'sha256': sha(ROOT/trait_original)},
    'destination': trait_destination, 'owner': 'kernel', 'business_logic_owner': None,
    'wire_export': False, 'reason': 'Generic model/time cutoff/count/delete helper; owner supplies setting/filter.',
    'proposed_entry': 49, 'actual_consumers': ['ai', 'commerce', 'content', 'government'],
    'preserve_original_platform_availability': True,
    'dependencies': ['Carbon\\CarbonImmutable', 'Illuminate\\Database\\Eloquent\\Builder',
                     'Illuminate\\Database\\Eloquent\\Model', 'Platform\\Contracts\\RetentionResult'],
    'proposed_only': True}
opis_source = 'vendor/opis/json-schema/composer.json'
opis = {'id': 'government.package.opis.json-schema', 'a1_ids': [], 'kind': 'package',
    'processes': ['http', 'worker', 'scheduler', 'console'], 'target': 'opis/json-schema',
    'source': {'path': opis_source, 'sha256': sha(ROOT/opis_source)}, 'disposition': 'active',
    'capability': None, 'depends_on': [], 'name': 'opis/json-schema'}
write('detail-common-move-recipes.json', {'status': 'exact_proposals_require_independent_recheck_and_root_grant',
    'contract_entries': exports, 'kernel_entry': trait, 'composer_classmap_additions': [e['source']['path'] for e in exports]+[trait_destination],
    'single_physical_source_rule': 'Move bytes unchanged; delete original tracked source; retain FQN and normal-root compatibility via exact classmap; no broad namespace exports.',
    'root_bootstrap_compatibility': 'Existing App\\Console\\Commands\\BootstrapCommand consumes TerritoryReader; no new runtime profile/command record.',
    'government_package_record': opis,
    'exact_shared_helper_request': {'path': 'scripts/hybrid/artifacts.py', 'function': 'refresh',
        'before': "runtime == 'platform'", 'after': "runtime in {'platform', 'government'}", 'only_effect': 'append opis/json-schema root for government as well'},
    'schema_source': {'path': 'Modules/Government/src/Domain/Reporting/Schema/contingent_payload.schema.json',
                      'sha256': sha(ROOT/'Modules/Government/src/Domain/Reporting/Schema/contingent_payload.schema.json')},
    'lock_sha256': sha(ROOT/'composer.lock'), 'ran_projection': False})
print(json.dumps({'php_files': len(files), 'A1_candidates': len(government),
                  'status': 'detail_planning_evidence_captured'}))

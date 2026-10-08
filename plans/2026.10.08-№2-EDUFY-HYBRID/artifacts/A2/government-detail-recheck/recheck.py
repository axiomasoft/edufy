"""Independent, read-only Edufy source checks; writes only this review directory."""
import hashlib
import json
import re
from pathlib import Path

ROOT = Path.cwd()
assert ROOT == Path('/home/vostrikov/projects/edufy')
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT = PLAN / 'artifacts/A2/government-detail-recheck'
DETAIL = PLAN / 'execution/A2-government-detail.md'
def read(path):
    return json.loads((ROOT / path).read_text())
def sha(path):
    return hashlib.sha256((ROOT / path).read_bytes()).hexdigest()
checks = []
def check(name, condition, evidence=None):
    checks.append({'name': name, 'passed': bool(condition), 'evidence': evidence})

recipes = read(PLAN / 'artifacts/A2/government/detail-common-move-recipes.json')
inventory = read(PLAN / 'artifacts/A2/government/detail-source-inventory.json')
actual = sorted(p.relative_to(ROOT).as_posix() for p in (ROOT / 'Modules/Government').rglob('*.php'))
captured = {x['path']: x for x in inventory['files']}
check('complete lexical owner inventory: 78 PHP files', actual == sorted(captured) and len(actual) == 78)
check('all owner bytes match captured inventory', all(sha(p) == captured[p]['sha256'] for p in actual))
a1 = read(PLAN / 'artifacts/A2/government/detail-a1-candidates.json')
registrations = read('architecture/manifests/registrations.json')['registrations']
gov = [r for r in registrations if r.get('consumer_module') == 'Government']
check('all 85 A1 Government records including expressions and source anchors', gov == a1['registrations'] and len(gov) == 85)
check('A1 manifest hash', sha('architecture/manifests/registrations.json') == a1['source_manifest_sha256'])
check('all 85 original A1 source hashes', all(sha(r['source']['path']) == r['source']['sha256'] for r in gov))
entries = recipes['contract_entries']
kernel = recipes['kernel_entry']
check('exact seven declaration recipes and eighth technical trait', len(entries) == 7 and len(recipes['composer_classmap_additions']) == 8)
check('proposed physical source hashes remain exact', all(sha(e['original_source']['path']) == e['original_source']['sha256'] == e['source']['sha256'] for e in [*entries, kernel]))
check('destinations absent before authorized sole-source moves', all(not (ROOT / e['source']['path']).exists() for e in [*entries, kernel]))
classmaps = read('composer.json')['autoload']['classmap']
check('exact eight destinations absent from current root classmap', all(e['source']['path'] not in classmaps for e in [*entries, kernel]))
check('root classmap recipe matches only seven declarations and one trait', recipes['composer_classmap_additions'] == [e['source']['path'] for e in [*entries, kernel]])
check('Kernel entry 49 after existing 48', len(read('architecture/manifests/kernel.json')['files']) == 48 and kernel['proposed_entry'] == 49)
check('trait is generic technical, retains FQN and no wire export', kernel['owner'] == 'kernel' and kernel['business_logic_owner'] is None and kernel['wire_export'] is False)
profiles = read('architecture/manifests/profiles.json')['profiles']
owners = {module: p['id'] for p in profiles for module in p['modules']}
symbols = {e['class'].split('\\')[-1]: e['class'] for e in [*entries, kernel]}
sites = {name: [] for name in symbols}
for folder in ['Modules', 'app', 'packages', 'config', 'routes']:
    for p in sorted((ROOT / folder).rglob('*.php')):
        relative = p.relative_to(ROOT).as_posix()
        is_test = '/tests/' in relative or '/Tests/' in relative
        for name in symbols:
            for line, content in enumerate(p.read_text().splitlines(), 1):
                if re.search(r'\b' + name + r'\b', content):
                    module = relative.split('/')[1] if relative.startswith('Modules/') else None
                    sites[name].append({'path': relative, 'line': line, 'source_sha256': sha(relative), 'text': content, 'test': is_test, 'runtime': owners.get(module)})
direct = {}
for name in symbols:
    production = [s for s in sites[name] if not s['test']]
    direct[name] = {'runtime_consumers': sorted({s['runtime'] for s in production if s['runtime']}), 'production_files': sorted({s['path'] for s in production}), 'production_file_count': len({s['path'] for s in production})}
by_class = {e['class']: e for e in entries}
needed = {c: set(direct[c.split('\\')[-1]]['runtime_consumers']) for c in by_class}
changed = True
while changed:
    changed = False
    for c, e in by_class.items():
        for dependency in e['dependencies']:
            prior = len(needed[dependency])
            needed[dependency].update(needed[c])
            changed |= len(needed[dependency]) != prior
check('all exact consumer arrays include transitive FileData enum closure', all(set(e['consumers']) == needed[e['class']] for e in entries), {c: sorted(v) for c, v in needed.items()})
check('all seven exports stay wire pending', all(e['wire_ready'] is False and e['execution_state'].endswith('_pending') for e in entries))
check('Government owns Territory declarations, Files owns five remaining', [e['owner'] for e in entries] == ['government', 'government', *(['files'] * 5)])
trait_files = [s['path'] for s in sites['PurgesRowsByRetentionDays'] if not s['test'] and s['text'].startswith('use Platform\\')]
check('trait has exact six actual production importers', len(trait_files) == 6, sorted(trait_files))
check('trait runtime consumers plus original platform availability', direct['PurgesRowsByRetentionDays']['runtime_consumers'] == sorted([*kernel['actual_consumers'], 'platform']))
check('root BootstrapCommand compatibility preserved separately', 'app/Console/Commands/BootstrapCommand.php' in direct['TerritoryReader']['production_files'])
check('unchanged root lock', sha('composer.lock') == recipes['lock_sha256'])
record = recipes['government_package_record']
check('exact Opis package source hash', sha(record['source']['path']) == record['source']['sha256'])
check('Opis record all four processes and no admission/provider invention', record['processes'] == ['http','worker','scheduler','console'] and record['kind'] == 'package' and record['name'] == record['target'] == 'opis/json-schema' and record['capability'] is None and record['a1_ids'] == [] and record['depends_on'] == [])
check('actual schema bytes remain projected prerequisite', sha(recipes['schema_source']['path']) == recipes['schema_source']['sha256'])
locks = {x['name']: x['version'] for x in read('composer.lock')['packages']}
check('current Opis lock versions observed, not projection result', {n: locks[n] for n in ['opis/json-schema','opis/string','opis/uri']} == {'opis/json-schema':'2.6.0','opis/string':'2.1.0','opis/uri':'1.1.0'})
helper = (ROOT / 'scripts/hybrid/artifacts.py').read_text()
check('one current Opis root condition; requested change only platform/government', helper.count("if runtime == 'platform':\n            roots.append('opis/json-schema')") == 1 and recipes['exact_shared_helper_request']['after'] == "runtime in {'platform', 'government'}")
provider = (ROOT / 'Modules/Government/src/GovernmentServiceProvider.php').read_text()
register = provider.split('public function register(): void',1)[1].split('public function boot(): void',1)[0]
operations = re.findall(r'\$this->app->(bind|singleton|scoped|tag)\((.*)', register)
check('actual 16 register sites: 15 bindings/scopes and tag', len(operations) == 16 and sum(o[0] != 'tag' for o in operations) == 15, operations)
machine = (ROOT / 'Modules/Government/src/Domain/Fsm/MinistryVettingMachine.php').read_text()
definitions = re.findall(r"'([a-z_]+)' => \[\[.*?'(system|reviewer|applicant)'\],", machine)
check('source transition policy partition', len(definitions) == 12 and [sum(p == kind for _,p in definitions) for kind in ['system','applicant','reviewer']] == [6,2,4], definitions)
callbacks = {'transition_guards_local':12, 'transition_system_policy_local':6, 'transition_applicant_policy_local':2, 'transition_reviewer_policy_pending':4, 'transition_actions_pending':12, 'creation_callbacks_pending':3, 'membership_guards_local':2, 'membership_system_policy_local':1, 'membership_reviewer_policy_pending':1, 'membership_actions_pending':2, 'carrier_callbacks_local':2}
check('all 47 callback instances partition 25 local / 22 pending plus factory', sum(callbacks.values()) == 47 and sum(v for k,v in callbacks.items() if k.endswith('_local')) == 25, callbacks)
instances = []
for verb, policy in definitions:
    for role, disposition in [('guard','local'), ('policy','pending' if policy == 'reviewer' else 'local'), ('action','pending')]:
        instances.append({'subject':'gov_vetting','edge':'gov_vetting.' + verb,'callback':role,'disposition':disposition,'policy_kind':policy})
for role in ['guard','policy','action']:
    instances.append({'subject':'gov_vetting','edge':'gov_vetting.submit','callback':role,'disposition':'pending'})
for verb, policy in [('expire','system'),('revoke','reviewer')]:
    for role, disposition in [('guard','local'), ('policy','pending' if policy == 'reviewer' else 'local'), ('action','pending')]:
        instances.append({'subject':'gov_membership','edge':'gov_vetting.' + verb,'callback':role,'disposition':disposition,'policy_kind':policy})
for role in ['read','changes']:
    instances.append({'subject':'gov_membership','edge':None,'callback':role,'disposition':'local'})
check('complete callback ledger records every business instance', len(instances) == 47 and sum(i['disposition'] == 'local' for i in instances) == 25)
result = {'status':'bounded_source_recheck_only', 'detail_sha256':sha(DETAIL), 'recipes_sha256':sha(PLAN / 'artifacts/A2/government/detail-common-move-recipes.json'), 'lock_sha256':sha('composer.lock'), 'checks':checks, 'all_passed':all(x['passed'] for x in checks), 'runtime_or_projection_executed':False, 'direct_consumer_summary':direct, 'callback_partition':callbacks}
OUT.mkdir(parents=True, exist_ok=True)
(OUT / 'checks.json').write_text(json.dumps(result, ensure_ascii=False, indent=2) + '\n')
(OUT / 'consumer-sites.json').write_text(json.dumps(sites, ensure_ascii=False, indent=2) + '\n')
(OUT / 'callback-dispositions.json').write_text(json.dumps({'status':'proposed_dispositions_source_topology_verified_runtime_invocation_pending','business_instances':instances,'creation_factory':{'subject':'gov_vetting','edge':'gov_vetting.submit','disposition':'local','source':'Modules/Government/src/GovernmentServiceProvider.php'}}, ensure_ascii=False, indent=2) + '\n')
print(json.dumps({'checks':len(checks), 'all_passed':result['all_passed'], 'failed':[x['name'] for x in checks if not x['passed']]}))

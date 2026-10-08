from pathlib import Path
import json,hashlib,re,subprocess
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent;PLAN=OUT.parents[2];AUTHOR=OUT.parent/'academy-implementation';STAGE=ROOT/'storage/hybrid/academy-implementation-review/probe-tree'
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
checks=[]
def check(value,label):
 assert value,label
 checks.append(label)
lease=json.loads((PLAN/'execution/A2-academy-source-lease.json').read_text());entry=json.loads((OUT/'entry-source-hashes.json').read_text());stable=json.loads((AUTHOR/'stable-source-hashes.json').read_text());inventory=json.loads((OUT/'source-inventory.json').read_text());classes=json.loads((OUT/'composer-inspect.json').read_text())['classmap'];fragment=json.loads((ROOT/lease['fragment']).read_text());provider=ROOT/'Modules/Clubs/src/ClubsServiceProvider.php';s=provider.read_text()
check(len(lease['owner_paths'])==len(set(lease['owner_paths']))==33,'exact unique lease33')
check(stable==entry['source'],'independent entry inventory matches author released source set')
for p in lease['owner_paths']:
 check(sha(ROOT/p)==entry['source'][p]==sha(STAGE/p),'unchanged root and own fresh stage '+p)
 check(inventory['php_files'][p]['sha256']==sha(ROOT/p) and inventory['php_files'][p]['parse_status']=='parsed','own real AST inventory '+p)
 if '/src/' in p:
  text=(ROOT/p).read_text();namespace=re.search(r'namespace ([^;]+);',text)[1];cls=re.search(r'final (?:readonly )?class (\w+)',text)[1];fqn=namespace+'\\'+cls
  check(classes[fqn]==p,'fresh Composer actual FQN '+fqn)
check(sha(provider)=='4085653fe37974a2daf67d619312164db8dfd40511f4dcbb19c35baad705c185','stable provider pin')
check(sha(ROOT/lease['fragment'])==entry['fragment_sha256']=='4cf08b0a240d921a4104c8549bccaa97c28d95de75fab9547be8c0ae2edd2161','stable repaired fragment pin')
check(sha(ROOT/'scripts/hybrid/artifacts.py')==entry['helper_sha256'],'shared helper unchanged during own execution')
changed=subprocess.check_output(['git','diff','--name-only','--','Modules/Clubs'],cwd=ROOT,text=True).splitlines();new=subprocess.check_output(['git','ls-files','--others','--exclude-standard','Modules/Clubs'],cwd=ROOT,text=True).splitlines()
check(set(changed+new)==set(lease['owner_paths']),'actual owner diff/newfiles equals lease')
for p in [*map(lambda n:'Modules/Clubs/src/Domain/Fsm/'+n,['ClubMembershipMachine.php','ClubVettingMachine.php']),*['Modules/Clubs/database/migrations/'+p.name for p in (ROOT/'Modules/Clubs/database/migrations').glob('*.php') if '020010' in p.name or '030000' in p.name]]:
 check((ROOT/p).read_bytes()==subprocess.check_output(['git','show','HEAD:'+p],cwd=ROOT),'real unchanged topology/local DDL '+p)
for p in lease['owner_paths']:
 if '/migrations/' not in p:continue
 current=(ROOT/p).read_text();old=subprocess.check_output(['git','show','HEAD:'+p],cwd=ROOT,text=True)
 normalized=current.replace('use Clubs\\Infrastructure\\Composition\\AcademyAdmission;\n','').replace("        AcademyAdmission::require('academy.migrations.cross_owner_fk');\n",'')
 check(normalized==old,'exact original migration body preserved '+p)
 check(len(re.findall(r"public function (?:up|down)\(\): void\s*\{\s*AcademyAdmission::require\('academy.migrations.cross_owner_fk'\);",current))==2,'both literal first-body guards '+p)
check(len(fragment['records'])==22 and len({r['id']for r in fragment['records']})==22,'22 actual unique registration records')
a1={r['id']:r for r in json.loads((OUT.parent/'academy-detail/a1-registrations.json').read_text())['records']}
for record in fragment['records']:
 check(record['provider']=='Clubs\\ClubsServiceProvider','record actual owning provider '+record['id'])
 check(record['source']['sha256']==sha(ROOT/record['source']['path']),'record real source hash '+record['id'])
 check(record['depends_on']==(['kernel.registrars']if record['kind']=='provider'else []),'exact dependencies '+record['id'])
 check(record['a1_ids'] and all(i in a1 for i in record['a1_ids']),'actual A1 declaration IDs '+record['id'])
 for slot,callback in record.get('callbacks',{}).items():
  if callback is None:continue
  text=(ROOT/callback['path']).read_text();line=text.splitlines()[callback['line']-1]
  check(callback['sha256']==sha(ROOT/callback['path']),'callback actual hash '+record['id']+':'+slot)
  check({'before':'->before(fn ()','listener':'Event::listen(ConnectionEstablished','visibility':'visibility: function ()'}[slot] in line,'callback real source witness '+record['id']+':'+slot)
 if record['kind']=='command':
  source=(ROOT/record['source']['path']).read_text();sig=re.search(r"protected \$signature = '([^']+)'",source)[1]
  check(record['signature']==sig and record['target']==sig.split()[0]and classes[record['class']]==record['source']['path'],'actual command/signature '+record['id'])
expected_kinds={'provider':1,'migration':1,'binding':7,'command':3,'schedule':1,'fsm':5,'attachment':1,'lifecycle':2,'handler':1}
check({k:sum(r['kind']==k for r in fragment['records'])for k in expected_kinds}==expected_kinds,'actual finite registration kind inventory')
check({role:sum(role in r['processes'] for r in fragment['records'])for role in ['http','worker','scheduler','console']}=={'http':17,'worker':17,'scheduler':21,'console':21},'all exact fragment role counts')
for r in fragment['records']:
 expect=['console']if r['kind']=='migration'else ['scheduler']if r['kind']=='schedule'else ['scheduler','console']if r['kind']=='command'else ['http','worker','scheduler','console'];check(r['processes']==expect,'exact record roles '+r['id'])
check(all(not c['available']for c in fragment['capabilities'].values()),'all Academy capability status stays unavailable')
check('require(\'academy.business\')'not in ''.join((ROOT/p).read_text()for p in lease['owner_paths']),'no blanket business admission')
for fqn,path in classes.items():
 if path.startswith('Modules/'):check(path.startswith('Modules/Clubs/'),'no foreign module executable class '+fqn)
foreign_declared=[]
for prefix in ['Identity\\','SchoolOrg\\','Files\\','Notifications\\','Platform\\','Contingent\\','Journal\\']:
 foreign_declared.extend((c,p) for c,p in classes.items() if c.startswith(prefix))
exports={e['class']:e['source']['path']for e in json.loads((ROOT/'architecture/manifests/kernel.json').read_text())['files']}
exports.update({e['class']:e['source']['path']for e in json.loads((ROOT/'architecture/manifests/contracts.json').read_text())['contracts']if 'academy' in e['consumers']})
check(all(exports.get(c)==p for c,p in foreign_declared),'every foreign namespace class is exact accepted Kernel/contract export')
held=json.loads((AUTHOR/'held-event-integrations.json').read_text());check(len(held['a1_metadata'])==6 and held['registration_accepted']is False,'all six real event schema/consumer entries HELD')
check(len(inventory['php_files'])==5565 and len(inventory['zero_site_files'])==315 and not inventory['parse_error_files'],'fresh entire shipped AST inventory remains raw pending')
check(inventory['owner_source_gate_accepted']is False and inventory['whole_A2_accepted']is False,'raw inventory no source/whole-A2 acceptance claim')
result={'status':'PASS_bounded_independent_source_fragment_review','checks':checks,'source_count':33,'source_hashes':entry['source'],'fragment_sha256':entry['fragment_sha256'],'helper_sha256':entry['helper_sha256'],'foreign_exact_exports':foreign_declared,'source_inventory_counts':{'php_files':5565,'sites':144934,'zero_site_files':315,'parse_errors':0},'whole_A2_accepted':False,'source_gate_accepted':False}
(OUT/'source-check.json').write_text(json.dumps(result,indent=2)+'\n');print(json.dumps({'checks':len(checks),'lease':33,'fragment':22,'status':'PASS'}))

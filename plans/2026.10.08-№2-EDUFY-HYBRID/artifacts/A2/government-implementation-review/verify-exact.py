from pathlib import Path
import hashlib,json,re,subprocess
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent;AUTHOR=OUT.parent/'government'
checks={}
def check(name,condition):
 checks[name]=bool(condition)
 if not condition:raise AssertionError(name)
def sha(path):return hashlib.sha256(path.read_bytes()).hexdigest()
def baseline(path):return subprocess.run(['git','show','HEAD:'+path],cwd=ROOT,check=True,capture_output=True).stdout
index=json.loads((AUTHOR/'evidence-index.json').read_text())
check('author_all_evidence_hashes_current',all(sha(AUTHOR/p)==h for p,h in index['evidence'].items()))
check('author_all_owner_hashes_current',all(sha(ROOT/p)==h for p,h in index['owner_source_hashes'].items()))
check('author_fragment_hash_current',sha(ROOT/'architecture/composition/government.json')==index['fragment_sha256'])
check('author_lock_hash_current',sha(ROOT/'composer.lock')==index['lock_sha256'])
check('author_final_index_hash_current',sha(AUTHOR/'evidence-index.json')==json.loads((AUTHOR/'final-checks.json').read_text())['evidence_index_sha256'])
move=json.loads((AUTHOR/'shared-moves-receipt.json').read_text()); entries=move['contracts']+[move['kernel_entry49']]
all_php=list((ROOT/'Modules').rglob('*.php'))+list((ROOT/'packages').rglob('*.php'))
for e in entries:
 source=ROOT/e['source']['path']; original=e['original_source']['path']
 check('byte_exact_move:'+original,source.read_bytes()==baseline(original))
 check('old_source_absent:'+original,not (ROOT/original).exists())
 check('export_hash_current:'+e['class'],sha(source)==e['source']['sha256'])
 namespace,name=e['class'].rsplit('\\',1)
 declarations=[]
 for p in all_php:
  s=p.read_text()
  if re.search(r'namespace\s+'+re.escape(namespace)+r'\s*[;{]',s) and re.search(r'\b(?:class|interface|enum|trait)\s+'+re.escape(name)+r'\b',s):declarations.append(p.relative_to(ROOT).as_posix())
 check('one_physical_declaration:'+e['class'],declarations==[e['source']['path']])
contracts=json.loads((ROOT/'architecture/manifests/contracts.json').read_text())['contracts']; old=json.loads(baseline('architecture/manifests/contracts.json'))['contracts']
check('old9_contract_entries_unchanged',len(old)==9 and contracts[:9]==old)
check('exact7_contract_entries',contracts[9:]==move['contracts'])
check('all7_wire_ready_false',all(e['wire_ready'] is False for e in contracts[9:]))
oldcomposer=json.loads(baseline('composer.json')); composer=json.loads((ROOT/'composer.json').read_text()); additions=composer['autoload']['classmap'][len(oldcomposer['autoload']['classmap']):]
check('exact8_composer_additions',additions==move['composer_classmap_additions'])
composer['autoload']['classmap']=composer['autoload']['classmap'][:-8]
check('no_other_composer_json_changes',composer==oldcomposer)
check('composer_lock_byte_unchanged',(ROOT/'composer.lock').read_bytes()==baseline('composer.lock'))
oldhelper=baseline('scripts/hybrid/artifacts.py').decode();helper=(ROOT/'scripts/hybrid/artifacts.py').read_text()
check('only_Opis_Government_condition',helper==oldhelper.replace("if runtime == 'platform':","if runtime in {'platform', 'government'}:"))
fragment=json.loads((ROOT/'architecture/composition/government.json').read_text()); records={r['id']:r for r in fragment['records']}
check('83_fragment_records_37_pending_capabilities',len(records)==83 and len(fragment['capabilities'])==37 and all(v['available'] is False for v in fragment['capabilities'].values()))
check('all83_fragment_source_hashes_current',all(sha(ROOT/r['source']['path'])==r['source']['sha256'] for r in records.values()))
check('provider_order_guard_before_AzGuard',records['government.provider.AzGuard.AzGuardServiceProvider']['depends_on']==['government.provider.Government'])
opis=records['government.package.opis.json-schema']
check('exact_Opis_root',opis['target']=='opis/json-schema' and opis['name']=='opis/json-schema' and opis['disposition']=='active' and opis['capability'] is None and opis['a1_ids']==[] and opis['depends_on']==[] and opis['source']['sha256']=='c0c77dac2c0645ed842e998cc47bf00944623bfd140665a8b2cd562d3a191ce4')
filter='Modules/Government/src/Domain/Showcase/Services/JurisdictionFilter.php'
check('G1_local_history_filter_unchanged',(ROOT/filter).read_bytes()==baseline(filter))
original=baseline('Modules/Government/src/GovernmentServiceProvider.php').decode(); current=(ROOT/'Modules/Government/src/GovernmentServiceProvider.php').read_text()
count=lambda s:{kind:len(re.findall(r'\$this->app->'+kind+r'\(',s))for kind in ['bind','singleton','scoped','tag']}
check('original16_registration_sites_preserved',count(original)==count(current)=={'bind':3,'singleton':3,'scoped':9,'tag':1})
stage=ROOT/'storage/hybrid/government-implementation-review/probe-tree'
check('fresh_stage_all_owner_sources_equal',all((stage/p).read_bytes()==(ROOT/p).read_bytes() for p in index['owner_source_hashes']))
check('no_source_acceptance_claim',json.loads((AUTHOR/'final-checks.json').read_text())['source_states_accepted'] is False)
(OUT/'exact-checks.json').write_text(json.dumps({'status':'bounded_exact_checks_pass','checks':checks,'owner_source_hashes':index['owner_source_hashes'],'fragment_sha256':index['fragment_sha256'],'author_index_sha256':sha(AUTHOR/'evidence-index.json'),'review_stage':str(stage.relative_to(ROOT))},indent=2)+'\n')
print(json.dumps({'checks':len(checks),'pass':all(checks.values())}))

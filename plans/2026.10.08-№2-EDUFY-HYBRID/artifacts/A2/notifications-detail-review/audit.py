from pathlib import Path
import hashlib,json,re,subprocess
ROOT=Path('/home/vostrikov/projects/edufy'); OUT=Path(__file__).resolve().parent
DETAIL=OUT.parent/'notifications-detail'
def sha(p): return hashlib.sha256(p.read_bytes()).hexdigest()
def write(n,d): (OUT/n).write_text(json.dumps(d,ensure_ascii=False,indent=2)+'\n')
inventory=json.loads((DETAIL/'source-inventory.json').read_text())
actual={p.relative_to(ROOT).as_posix():sha(p) for p in (ROOT/'Modules/Notifications').rglob('*.php')}
recorded={r['path']:r['sha256'] for r in inventory['files']}
assert actual==recorded and len(actual)==51
ledger={}
for name,key in [('registrations','registrations'),('code','links'),('data','links')]:
 d=json.loads((DETAIL/('a1-'+name+'.json')).read_text()); original=json.loads((ROOT/d['input']).read_text())[key]
 selected=[r for r in original if r.get('consumer_module')=='Notifications' or r.get('source',{}).get('path','').startswith('Modules/Notifications/')]
 assert selected==d['records'] and d['input_sha256']==sha(ROOT/d['input'])
 ledger[name]={'count':len(selected),'input_sha256':sha(ROOT/d['input']),'exact_records_equal':True}
request=json.loads((DETAIL/'common-dependency-request.json').read_text())
profiles={m:p['id'] for p in json.loads((ROOT/'architecture/manifests/profiles.json').read_text())['profiles'] for m in p['modules']}
exports=[]
for r in request['requests']:
 path=ROOT/r['source']['path']; assert sha(path)==r['source']['sha256']
 assert not re.search(r'\b(app|resolve|shell_exec|file_get_contents|class_exists|is_subclass_of|dispatch)\s*\(|DB::|Schema::|extends\s+Model',path.read_text())
 sites=[]
 for area in ['Modules','app','packages','routes','tests']:
  for p in (ROOT/area).rglob('*.php'):
   if r['class'] in p.read_text():
    rel=p.relative_to(ROOT).as_posix(); module=rel.split('/')[1] if area=='Modules' else None
    sites.append({'path':rel,'sha256':sha(p),'runtime':profiles.get(module),'test_only':area=='tests'})
 consumers=sorted({s['runtime'] for s in sites if s['runtime']})
 expected=(r.get('consumers_including_signature_closure') or r['consumers'])
 assert set(consumers)<=set(expected)
 exports.append({**{k:r[k] for k in ['class','owner','source','destination','kind','dependencies','wire_ready']},'consumers':expected,'actual_direct_consumers':consumers,'actual_direct_sites':sorted(sites,key=lambda s:s['path']),'purity_manual_review':True,'source_bytes':path.stat().st_size})
for r in request['requests'][:6]:
 assert set(r['dependencies'])<=set(e['class'] for e in exports[:6])
bootstrap=ROOT/'app/Console/Commands/BootstrapCommand.php'
assert all(r['class'] not in bootstrap.read_text() for r in request['requests'])
write('common-export-decision.json',{'decision':'PASS_EXACT_PURE_COMPATIBILITY_EXTRACTION_ONLY','owner_detail_accepted':False,'source_implementation_grant':False,'git_head':subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip(),'requests':exports,'byte_identical_single_physical_source_required':True,'wire_ready':False,'bootstrap_command':{'path':str(bootstrap.relative_to(ROOT)),'sha256':sha(bootstrap),'no_seven_declaration_reference':True,'excluded_compatibility_root':True},'excluded':['providers','ORM','DatabaseCategoryRegistry','RegisterModuleCategories','ModuleIdentity','TrustedNotificationProducer','NotificationBus','NotificationProducer','foreign helpers','business implementations'],'root_prerequisites':['exact contracts/classmap/package provenance integration','transitive consumer metadata includes notifications itself','single physical source and classmap lookup proof']})
operations=json.loads((DETAIL/'operation-plan.json').read_text())
write('source-checks.json',{'source_php':len(actual),'source_inventory_exact':True,'source_hashes':actual,'a1':ledger,'capabilities':len(operations['capabilities']),'default_admissions':len(operations['container_default_admissions']),'method_admissions':len(operations['method_admissions']),'method_map_missing_case_ids':all('case_ids' not in r for r in operations['method_admissions']),'constructors_not_concretely_classified':json.loads((DETAIL/'foreign-inputs.json').read_text())['status'],'sha256':{p.name:sha(p) for p in DETAIL.iterdir() if p.is_file()},'no_owner_boot_or_DB_acceptance':True})
print(json.dumps({'source_php':len(actual),'a1':ledger,'exports':len(exports),'decision':'PASS_EXACT_PURE_COMPATIBILITY_EXTRACTION_ONLY','operations':[len(operations['capabilities']),len(operations['container_default_admissions']),len(operations['method_admissions'])]}))

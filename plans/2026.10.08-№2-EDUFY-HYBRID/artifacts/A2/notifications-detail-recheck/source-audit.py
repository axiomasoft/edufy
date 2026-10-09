from pathlib import Path
import hashlib,json,re,subprocess
ROOT=Path('/home/vostrikov/projects/edufy');OUT=Path(__file__).resolve().parent;AUTHOR=OUT.parent/'notifications-detail-correction';ORIGINAL=OUT.parent/'notifications-detail'
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
read=lambda n:json.loads((AUTHOR/(n+'.json')).read_text())
checks=[]
def check(i,v):
 checks.append({'id':i,'pass':bool(v)})
 if not v:raise AssertionError(i)
check('Edufy cwd/Gitroot',Path.cwd()==ROOT and subprocess.check_output(['git','rev-parse','--show-toplevel'],text=True).strip()==str(ROOT))
detail=AUTHOR.parents[2]/'execution/A2-notifications-detail.md';terminal=read('terminal-result');envelope=read('implementation-envelope')
check('exact detail subject',sha(detail)=='74d23695ec6d41d0492ac522f1d15e6ba0b4825da13c6d5f5bada2582e21fecf')
check('exact author terminal subject',sha(AUTHOR/'terminal-result.json')=='b4aa27bfb3aef4feaa55924c60ce5eb0c29e8649f2299642cfd72e471556b32e')
for name,expected in terminal['artifacts_sha256'].items():check('author artifact '+name,sha(AUTHOR/name)==expected)
for key in ['finite_audit','real_target']:
 receipt=terminal['verification'][key];check('author receipt '+key,sha(ROOT/receipt.get('receipt','plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/notifications-detail-correction/target-receipt.json'))==receipt['receipt_sha256'])
files=read('source-inventory')['files'];actual=sorted(str(p.relative_to(ROOT)) for p in (ROOT/'Modules/Notifications').rglob('*.php'))
check('exact45ownerPHP',len(files)==45 and actual==sorted(x['path'] for x in files))
source={x['path']:(ROOT/x['path']).read_text() for x in files}
for x in files:check('current source '+x['path'],sha(ROOT/x['path'])==x['sha256'])
# Independent lexical comparison of exact current signatures and every argument.
normalize=lambda s:re.sub(r'\s+','',s).rstrip(',')
pm=read('parameter-map');params=pm['parameters'];check('47arguments16signatures',len(params)==47 and len(pm['signatures'])==16)
for sig in pm['signatures']:
 s=source[sig['source']['path']];method=sig['method'];match=re.search(r'public\s+function\s+'+method+r'\s*\((.*?)\)',s,re.S);check('actual signature '+sig['class'],match is not None and normalize('public function '+method+'('+match[1]+')')==normalize(sig['existing_signature']))
 uses={m.group(2) or m.group(1).split('\\')[-1]:m.group(1) for m in re.finditer(r'^use\s+([^; ]+)(?:\s+as\s+(\w+))?;',s,re.M)};namespace=re.search(r'namespace\s+([^;]+);',s)[1]
 parts=[x.strip() for x in match[1].strip().strip(',').split(',') if x.strip()];check('argument count/order '+sig['class'],len(parts)==len(sig['fixture_parameters']))
 for arg,row in zip(parts,sig['fixture_parameters']):
  name=re.search(r'\$(\w+)',arg)[1];typepart=re.sub(r'\b(public|protected|private|readonly)\s+','',arg).split('$')[0].strip();bare=typepart.lstrip('?');fqn='array' if bare=='array' else uses.get(bare,namespace+'\\'+bare)
  check('actual argument '+row['id'],normalize(arg)==normalize(row['existing_declaration']) and name==row['name'] and row['existing_fqn']==fqn and row['existing_type']==typepart)
  check('planned argument '+row['id'],row['planned_real_type']==fqn and row['planned_declaration']==(arg.split('=')[0].strip()+' = []' if bare=='array' else re.sub(r'\??'+re.escape(bare)+r'\s+\$'+name+r'.*',bare+'|false|null $'+name+' = null',arg)))
methods=read('method-map')['methods'];caps=read('capability-map')['capabilities'];defaults=read('default-map')['defaults'];cases=read('case-map')['cases'];surfaces=read('surface-map')['surfaces'];branches=read('branch-map')['cases'];preserve=read('preservation-map')['cases'];allcases=cases+surfaces+branches+preserve
check('30/22/24/369',len(caps)==30 and len(defaults)==22 and len(methods)==24 and len(allcases)==369)
check('unique finite cases',len({c['id'] for c in allcases})==369)
cl={c['capability']:c for c in caps};ml={m['id']:m for m in methods};dl={d['id']:d for d in defaults};ids={c['id'] for c in allcases}
for c in caps:
 check('capability joins '+c['capability'],all(i in ml for i in c['method_ids']) and all(i in dl for i in c['default_ids']) and all(i in ids for i in c['case_ids']))
 check('capability metadata distinction '+c['capability'],c['available'] is False and (bool(c['case_ids']) or c['capability']=='notifications.files'))
for m in methods:
 s=source[m['source']['path']];method=m['key'].split('.')[-1];match=re.search(r'public\s+function\s+'+method+r'\s*\((.*?)\)',s,re.S)
 check('method args '+m['id'],match is not None and normalize(match[1])==normalize(m['actual_parameters']))
 check('method exact first source span '+m['id'],m['first_effect_expression'] in s.splitlines()[m['first_effect']['line']-1] and m['source']['line']<=m['first_effect']['line']<=m['range_end'])
 required=set(re.findall(r'\$(\w+)(?:\s*,|\s*$)',match[1]));inputs=set(m['inputs']);check('finite required named inputs '+m['id'],required<=inputs or m['id'] in {'ND-M08','ND-M09'})
 check('method local audit joins '+m['id'],m['operation_record_id']=='nd.operation.'+m['key'] and m['admission_record_id']=='nd.admission.'+m['key'] and set(m['case_ids'])=={c['id'] for c in cases if c.get('source_record_id')==m['id']})
for c in cases:check('case named envelope '+c['id'],c['expected']==cl[c['capability']]['expected'] and c['status']=='required_after_owner_implementation_not_executed')
for d in defaults:check('default joined finite modes '+d['id'],set(d['case_ids'])=={d['id']+'.make_'+x for x in ['exact','alias_to_exact','contextual_exact']})
a1={n:{x['id'] for x in json.loads((ORIGINAL/(n+'.json')).read_text())['records']} for n in ['a1-code','a1-data','a1-registrations']}
for entry in methods+surfaces+branches:
 for k,v in entry.get('A1',{}).items():check('historical A1 ids '+entry['id']+' '+k,set(v)<=a1[k])
for c in branches:
 if c['id'].startswith('ND-A.foreign-helper.'):
  candidate=c['inputs']['catalog_candidate'];check('actual helper bytes '+c['id'],sha(ROOT/candidate['path'])==candidate['sha256'] and candidate['executed'] is False and 'line19 is_subclass_of' in c['trap'])
check('11 scanner helper cases',sum(c['id'].startswith('ND-A.foreign-helper.') for c in branches)==11)
check('12migration2factory3channel1held',sum(c['id'].startswith('ND-S.migration.') for c in surfaces)==12 and sum(c['id'].startswith('ND-S.factory.') for c in surfaces)==2 and sum(c['id'].startswith('ND-S.channel.') for c in surfaces)==3 and len(surfaces)==18)
check('erasure first delete retained','NotificationPreference::query()->where' in source['Modules/Notifications/src/Infrastructure/Erasure/NotificationErasureHandler.php'].splitlines()[20])
check('Notify catches pending rethrow specified','immediately rethrow actual App' in envelope['source_rules']['catch'] and 'catch (\\Throwable $exception)' in source['Modules/Notifications/src/Application/Notify.php'] and 'catch (\\Throwable $exception)' in source['Modules/Notifications/src/Application/Digest/DigestJob.php'])
check('local category lookup not blanket guarded','Do not blanket-guard local CategoryRegistry' in detail.read_text())
check('existing unsupported club preserved',"'clubs.sessions.materialized' => ['category' => 'clubs', 'audience' => 'club']" in source['Modules/Notifications/resources/event-routing.php'])
check('held dependencies exact',{d['id'] for d in envelope['dependencies']}=={'ND-H1','ND-H2','ND-H3','ND-H4'})
check('no owner source lease',envelope['source_write_grant'].startswith('none;') and envelope['counts']=={'existing':25,'new':2,'fragment':1,'total':28})
for x in envelope['existing_owner_paths']:check('prospective source hash '+x['path'],sha(ROOT/x['path'])==x['sha256'])
for x in envelope['prospective_new_owner_paths']:check('prospective path absent '+x,not (ROOT/x).exists())
check('contracts23/Kernel49',len(json.loads((ROOT/'architecture/manifests/contracts.json').read_text())['contracts'])==23 and len(json.loads((ROOT/'architecture/manifests/kernel.json').read_text())['files'])==49)
original=json.loads((OUT.parent/'notifications-detail-review/target-receipts.json').read_text())['container'];check('original14negativecases preserved',original['exit_code']==0 and len(original['result']['cases'])==14)
audit=read('audit');target=read('target-receipt');check('author572/118 explicitly mechanisms',audit['check_count']==572 and target['result']['case_count']==118 and not target['owner_boot_or_business_proof'])
for c in target['result']['cases']:check('recorded target zero factories '+c['case'],c.get('effects',0)==0)
result={'status':'source_and_report_consistency_PASS_mechanism_ND_R1_MAJOR_separately','argv':['python3',str(Path(__file__).resolve())],'exit_code':0,'check_count':len(checks),'checks':checks,'detail_sha256':sha(detail),'author_terminal_sha256':sha(AUTHOR/'terminal-result.json'),'owner_source_sha256':{x['path']:x['sha256'] for x in files},'coverage':{'capabilities':30,'defaults':22,'methods':24,'parameters':47,'owner_php':45,'specified_cases':369,'author_actual_mechanism_cases':118,'author_audit_checks':572,'product_implementation_cases':0}}
(OUT/'source-audit.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n');print(json.dumps({k:result[k] for k in ['status','exit_code','check_count']}))

#!/usr/bin/env python3
"""Finite source-backed ND-D1 specification; does not mutate product source."""
from pathlib import Path
import hashlib,json,re,subprocess
ROOT=Path('/home/vostrikov/projects/edufy'); OUT=Path(__file__).resolve().parent; OLD=OUT.parent/'notifications-detail'
assert Path.cwd()==ROOT and Path(subprocess.check_output(['git','rev-parse','--show-toplevel'],text=True).strip())==ROOT
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
def write(n,d): (OUT/n).write_text(json.dumps(d,ensure_ascii=False,indent=2)+'\n')
plan=json.loads((OLD/'operation-plan.json').read_text()); caps=plan['capabilities']; defaults=plan['container_default_admissions']
ledgers={n:json.loads((OLD/(n+'.json')).read_text())['records'] for n in ['a1-code','a1-data','a1-registrations']}
def attr(path,start=1,end=99999):
 return {n:[r['id'] for r in rows if r['source']['path']==path and start<=r['source']['line']<=end] for n,rows in ledgers.items()}
def source(path,line=1): return {'path':path,'line':line,'sha256':sha(ROOT/path)}
def envelope(cap):return {'error':{'code':'capability_unavailable','operation':cap,'owner':caps[cap]['owner'],'reason':caps[cap]['reason']}}
def method_info(path,name):
 s=(ROOT/path).read_text(); m=re.search(r'public (?:static )?function '+re.escape(name)+r'\s*\((.*?)\)\s*:\s*([^\s{]+)\s*\{',s,re.S);assert m,(path,name)
 start=s.count('\n',0,m.start())+1; a=m.end();depth=1;i=a
 # selected methods have no braces in strings affecting final method range except interpolations, balanced anyway
 while depth:
  if s[i]=='{':depth+=1
  if s[i]=='}':depth-=1
  i+=1
 return start,s.count('\n',0,i)+1,m.group(1).strip(),s[a:i-1]
anchors=[
('notify','authorize('),('notifyRecipients','authorize('),('deferParentNotification','authorize('),('enqueueDigest','assertSchool('),('sweepDigestIntents','app(DataLifecycleRegistry'),
('notifyRecipients','container->make('),('run','schools->schoolIds('),('handle','$this->info('),('handle',"$this->option('limit')"),
('resolve',"if ($route['audience']"),('potentialParentIds',"$studentIds = match"),('handle','app(TrustedNotificationProducer'),
('register','modules->modules('),('caller','debug_backtrace('),('shortFor','modules->modules('),('register','identity->caller('),
('forEvent','events->definition('),('resolve','tenant->schoolId('),('integer','$this->resolve('),('resolve','settings->resolve('),
('allows','settings->resolve('),('purge',"$this->partitions->purge("),('erase','NotificationPreference::query('),('violatingFiles','shell_exec(')]
# operation plan ordering differs; use exact (path,method) anchors keyed by class+method
anchor_map={
'Notify.notify':'$this->authorize(', 'Notify.notifyRecipients':'$this->authorize(', 'Notify.deferParentNotification':'$this->authorize(', 'Notify.enqueueDigest':'$this->tenant->assertSchool(', 'Notify.sweepDigestIntents':'app(DataLifecycleRegistry',
'TransferNotifier.notifyRecipients':'$this->container->make(', 'DigestJob.run':'$this->schools->schoolIds(', 'SendDigestCommand.handle':'$this->info(', 'RelayNotificationDeliveryIntentsCommand.handle':"$this->option('limit')",'ResolveRecipients.resolve':"if ($route['audience']",'ResolveRecipients.potentialParentIds':'$studentIds = match', 'RouteDomainEventListener.handle':'app(TrustedNotificationProducer', 'RegisterModuleCategories.register':'$this->modules->modules(', 'ModuleIdentity.caller':'debug_backtrace(', 'ModuleIdentity.shortFor':'$this->modules->modules(', 'DatabaseCategoryRegistry.register':'$this->identity->caller(', 'TrustedNotificationProducer.forEvent':'$this->events->definition(', 'RecipientSettings.resolve':'$this->tenant->schoolId(', 'RecipientSettings.integer':'$this->resolve(', 'ResolveCrisisRecipients.resolve':'$this->settings->resolve(', 'ChannelAllowlist.allows':'$this->settings->resolve(', 'NotificationRetentionPolicy.purge':'$this->partitions->purge(', 'NotificationErasureHandler.erase':'NotificationPreference::query(', 'DigestFlagWriterDetector.violatingFiles':'shell_exec('}
base={'id':'019a0000-0000-7000-8000-000000000001','school':'019a0000-0000-7000-8000-000000000002','at':"new DateTimeImmutable('2026-10-09T12:00:00Z')",'category':'NotificationCategory::Enrollment','event':{'constructor':'Platform\\Contracts\\EventEnvelopeData','eventId':'019a0000-0000-7000-8000-000000000003','name':'contingent.enrollment.activated','schemaVersion':1,'occurredAt':'2026-10-09T12:00:00Z','schoolId':'019a0000-0000-7000-8000-000000000002','actor':{'type':'user','id':'019a0000-0000-7000-8000-000000000001'},'payload':{'user_id':'019a0000-0000-7000-8000-000000000001','student_id':'019a0000-0000-7000-8000-000000000001','session_id':'019a0000-0000-7000-8000-000000000004','assignment_id':'019a0000-0000-7000-8000-000000000005','verification_id':'019a0000-0000-7000-8000-000000000006','status':'approved','resolution_kind':'human','initiated_by':'019a0000-0000-7000-8000-000000000001','decision':'approved'}}}
inputs={
'Notify.notify':{'recipientId':'$id','category':'$category','payload':{'message':'finite probe'},'schoolId':'$school'},
'Notify.notifyRecipients':{'userIds':['$id'],'payload':{'message':'finite probe'},'schoolId':'$school'},
'TransferNotifier.notifyRecipients':{'userIds':['$id'],'payload':{'message':'finite probe'},'schoolId':'$school'},
'Notify.deferParentNotification':{'parentId':'$id','schoolId':'$school','category':'$category','payload':{'event_id':'$event.eventId'},'dueAt':'$at','visibility':'mark','entityId':'$id'},
'Notify.enqueueDigest':{'recipientId':'$id','schoolId':'$school','notificationId':'$id','notificationCreatedAt':'$at','windowStartsAt':"new DateTimeImmutable('2026-10-08T12:00:00Z')",'windowEndsAt':'$at','channels':['NotificationChannel::InApp']},
'Notify.sweepDigestIntents':{'limit':100},'DigestJob.run':{'now':'$at'},'SendDigestCommand.handle':{},'RelayNotificationDeliveryIntentsCommand.handle':{'command_options':{'limit':100}},
'ResolveRecipients.resolve':{'event':'$event','route':{'audience':'user','category':'enrollment'}},'ResolveRecipients.potentialParentIds':{'event':'$event','route':{'audience':'student','category':'enrollment'}},'RouteDomainEventListener.handle':{'event':'$event'},
'RegisterModuleCategories.register':{},'ModuleIdentity.caller':{},'ModuleIdentity.shortFor':{'name':'Contingent'},'DatabaseCategoryRegistry.register':{'definition':"new CategoryDefinition(key: new CategoryKey('enrollment'), allowedChannels: [NotificationChannel::InApp], description: 'probe')"},'TrustedNotificationProducer.forEvent':{'event':'$event','operation':'counter-increment closure','caller':'real RouteDomainEventListener adapter; unrelated direct caller separately denied'},'RecipientSettings.resolve':{'key':'ntf.digest_mode','recipientId':'$id'},'RecipientSettings.integer':{'key':'ntf.digest_send_hour','recipientId':'$id'},'ResolveCrisisRecipients.resolve':{},'ChannelAllowlist.allows':{'category':'$category','channel':'NotificationChannel::Email','schoolId':'$school','category_fixture':{'allowedChannels':['InApp','Email'],'isCrisisFloor':False}},'NotificationRetentionPolicy.purge':{'at':"CarbonImmutable::parse('2026-10-09T12:00:00Z')"},'NotificationErasureHandler.erase':{'subjectUserId':'$id','deadline':None},'DigestFlagWriterDetector.violatingFiles':{}}
methods=[];cases=[]
for i,r in enumerate(plan['method_admissions'],1):
 p=r['source']['path']; n=r['method']; key=Path(p).stem+'.'+n; start,end,params,body=method_info(p,n); anchor=anchor_map[key];pos=(ROOT/p).read_text().index(anchor,(ROOT/p).read_text().index('function '+n+'('));line=(ROOT/p).read_text().count('\n',0,pos)+1
 mid='ND-M%02d'%i; cap=r['capability'];case_ids=[]
 modes=['direct_new_defaults_then_method','build_bound_then_method','build_contextual_then_method','injected_dependencies_then_method','BoundMethod_named_arguments']
 if key.endswith('Command.handle'):modes=['actual_BoundMethod_bound_defaults','actual_BoundMethod_contextual_defaults','actual_BoundMethod_named_dependency','registered_console_command','scheduler_command']
 for mode in modes:
  cid=mid+'.'+mode;case_ids.append(cid);cases.append({'id':cid,'operation_record_id':'nd.operation.'+key,'admission_record_id':'nd.admission.'+key,'source_record_id':mid,'capability':cap,'source':source(p,line),'invocation':mode,'inputs':inputs[key],'branch':'settings after two local allowlist branches' if key=='ChannelAllowlist.allows' else 'parent branch after seven local empty branches' if key=='ResolveRecipients.potentialParentIds' else 'attested adapter after caller denial' if key=='TrustedNotificationProducer.forEvent' else 'entry before first effect','first_effect_trap':anchor,'expected':envelope(cap),'zero_counters':['foreign_autoload','foreign_constructor','db','network','dispatch','shell','callback','retry_write','log','success_output'],'status':'required_after_owner_implementation_not_executed'})
 methods.append({'id':mid,'key':key,'source':source(p,start),'range_end':end,'actual_parameters':params,'capability':cap,'owner':caps[cap]['owner'],'reason':caps[cap]['reason'],'first_effect':source(p,line),'first_effect_expression':anchor,'inputs':inputs[key],'A1':attr(p,start,end),'operation_record_id':'nd.operation.'+key,'admission_record_id':'nd.admission.'+key,'case_ids':case_ids})
# Exact collaborator signature rows. All class arguments are lazy unions, including inert locals;
# array is not a collaborator and keeps actual injected driver map.
constructors=[];parameters=[]
for p in sorted({m['source']['path'] for m in methods}):
 s=(ROOT/p).read_text();ns=re.search(r'namespace ([^;]+);',s).group(1);cl=Path(p).stem;imports={v.split('\\')[-1]:v for v in re.findall(r'^use ([^; ]+);',s,re.M)}
 for func in ['__construct','handle'] if cl.endswith('Command') else ['__construct']:
  match=re.search(r'public function '+func+r'\s*\((.*?)\)',s,re.S)
  if not match:continue
  actual=match.group(1);parts=[x.strip() for x in actual.split(',') if x.strip()];planned=[];rows=[]
  for j,x in enumerate(parts,1):
   pm=re.fullmatch(r'(?:(private|public|protected)\s+)?(?:(readonly)\s+)?([?\\\w|]+)\s+\$(\w+)(?:\s*=\s*(.+))?',x);assert pm,(p,x)
   visibility,readonly,t,name,default=pm.groups();real=t.lstrip('?');fqn=imports.get(real,ns+'\\'+real) if real!='array' else 'array';pt='array' if t=='array' else real+'|false|null';pd='[]' if t=='array' else 'null';decl=' '.join(y for y in [visibility,readonly,pt,'$'+name,'= '+pd] if y)
   linked=[m for m in methods if m['source']['path']==p];inv=linked[0]['key'];cap=linked[0]['capability']
   foreign_cap=defaults.get(fqn);rule='Preserve supplied array exactly; default []; never manufacture delivery ack.' if t=='array' else 'After method/branch admission, use supplied RealType instance unchanged, otherwise resolve exact RealType via existing container. Union false/null are lazy sentinels; never call a sentinel or mutate readonly property.'
   row={'id':'ND-P%03d'%(len(parameters)+1),'source':source(p,s.count('\n',0,match.start())+1),'method':func,'ordinal':j,'name':name,'existing_declaration':x,'existing_type':t,'existing_fqn':fqn,'existing_default':default if default is not None else {'required':True},'planned_declaration':decl,'planned_real_type':fqn,'planned_default':pd,'lazy_rule':rule,'first_invocation':inv,'method_capability':cap,'dependency_default_capability':foreign_cap,'first_effect':linked[0]['first_effect'],'method_ids':[m['id'] for m in linked]}
   rows.append(row['id']);parameters.append(row);planned.append(decl)
  constructors.append({'source':source(p,s.count('\n',0,match.start())+1),'class':ns+'\\'+cl,'method':func,'existing_signature':'public function '+func+'('+actual+')','planned_signature':'public function '+func+'('+', '.join(planned)+')','parameter_ids':rows,'fixture_class':'NDCorrection'+cl,'fixture_parameters':[r for r in parameters if r['id'] in rows]})
write('parameter-map.json',{'status':'source_exact_proposed_rewrites_not_product_changes','count':len(parameters),'signatures':constructors,'parameters':parameters})
write('method-map.json',{'count':len(methods),'input_constants':base,'methods':methods})
# Finite default targets, both abstracts and dangerous concrete defaults; aliases/contextual targets must normalize before guard.
default_rows=[]
for i,(target,cap) in enumerate(defaults.items(),1):
 related=[m['id'] for m in methods if m['capability']==cap or any(r['existing_fqn']==target and m['id'] in r['method_ids'] for r in parameters)]
 cid='ND-D%02d'%i;dids=[]
 for mode in ['make_exact','make_alias_to_exact','make_contextual_exact']:
  caseid=cid+'.'+mode;dids.append(caseid);cases.append({'id':caseid,'target':target,'capability':cap,'invocation':mode,'inputs':{'target':target,'alias':'nd.correction.alias.'+str(i)} if mode=='make_alias_to_exact' else {'target':target},'operation_record_id':'nd.default.'+target,'admission_record_id':'nd.default-admission.'+target,'source_record_ids':related,'expected':envelope(cap),'first_effect_trap':'global beforeResolving before typed callback is_subclass_of or foreign class lookup; throwing foreign autoload watcher plus factory trap','zero_counters':['foreign_autoload','foreign_constructor','db','network','dispatch','shell'],'status':'required_after_owner_implementation_not_executed'})
 default_rows.append({'id':cid,'target':target,'capability':cap,'owner':caps[cap]['owner'],'reason':caps[cap]['reason'],'method_ids':related,'parameter_ids':[r['id'] for r in parameters if r['existing_fqn']==target],'operation_record_id':'nd.default.'+target,'admission_record_id':'nd.default-admission.'+target,'case_ids':dids,'resolution_rule':'Guard normalized exact abstract/concrete target before Laravel typed callbacks; for alias guard normalized target, preserve contextual binding but deny before its factory. Direct build bypass is covered by union signature + method admission, not this hook.'})
write('default-map.json',{'count':len(default_rows),'defaults':default_rows})
# Shipped migration bodies are direct calls; framework preconnection is a distinct held root case.
surfaces=[]
for i,p in enumerate(sorted((ROOT/'Modules/Notifications/database/migrations').glob('*.php')),1):
 path=str(p.relative_to(ROOT));s=p.read_text()
 for meth in ['up','down']:
  start,end,params,body=method_info(path,meth); lines=s.splitlines();first=next((ln,lines[ln-1].strip()) for ln in range(start+2,end) if lines[ln-1].strip() and not lines[ln-1].strip().startswith('//'))
  cid='ND-S.migration.%02d.%s'%(i,meth);surfaces.append({'id':cid,'source':source(path,start),'method':meth,'capability':'notifications.migrations.execute','inputs':{},'first_effect':source(path,first[0]),'first_effect_trap':first[1],'A1':attr(path,start,end),'operation_record_id':'nd.migration.'+p.stem+'.'+meth,'admission_record_id':'nd.migration-admission.'+p.stem+'.'+meth,'expected':envelope('notifications.migrations.execute'),'invocation':'require shipped migration class then direct body; entry admission before model construction/Schema/DDL/foreign lookup','zero_counters':['model_constructor','foreign_autoload','db','network','ddl'],'status':'required_after_owner_implementation_not_executed'})
for ch in ['push','email','sms']:
 path='Modules/Notifications/src/Infrastructure/Channels/UnconfiguredChannelDriver.php';cid='ND-S.channel.'+ch;surfaces.append({'id':cid,'source':source(path,21),'capability':'notifications.channels.'+ch,'inputs':{'constructor':{'channel':'NotificationChannel::'+ch.title()},'deliver':"new NotificationDeliveryData(notification: new NotificationData(id: $id, createdAt: $at, recipientId: $id, category: 'enrollment', payload: [], schoolId: $school), deliveryKey: 'finite-stable-key')"},'invocation':'direct new or named make/build then deliver; channel() remains local','first_effect_trap':'deliver entry before current unconfigured LogicException / any external driver','expected':envelope('notifications.channels.'+ch),'operation_record_id':'nd.channel.'+ch,'admission_record_id':'nd.channel-admission.'+ch,'A1':attr(path),'zero_counters':['network','db','dispatch','fake_ack'],'status':'required_after_owner_implementation_not_executed'})
# Exclusion decisions are concrete, no definition guard invented.
for p in sorted((ROOT/'Modules/Notifications/database/factories').glob('*.php')):
 surfaces.append({'id':'ND-S.factory.'+p.stem,'source':source(str(p.relative_to(ROOT))), 'invocation':'production final-tree exclusion; actual Composer classmap and autoload absence check for exact path/FQN','expected':'not in production artifact; separate isolated owner fixture only after foreign fixture ownership granted','A1':attr(str(p.relative_to(ROOT))),'capability':None,'status':'required_exclusion_after_owner_implementation'})
surfaces.append({'id':'ND-S.framework-migrate','capability':'notifications.migrations.execute','invocation':'real framework migrate command before connection creation/resolution','inputs':{'command':'migrate','path':'Modules/Notifications/database/migrations'},'expected':envelope('notifications.migrations.execute'),'first_effect_trap':'DatabaseManager connection / migrator repository existence check','status':'HELD: root framework API and native process harness, no owner-only proof'})
write('surface-map.json',{'count':len(surfaces),'surfaces':surfaces})
# Exact finite local branches and alternative unavailable paths.
local=[]
def loc(id,path,method,branch,expected,trap,inputs):
 local.append({'id':id,'source':source(path),'method':method,'branch':branch,'inputs':inputs,'expected':expected,'trap':trap,'A1':attr(path),'status':'required_owner_validation_not_executed'})
rpath='Modules/Notifications/src/Application/Routing/ResolveRecipients.php'
for audience in ['user','user_if_present','club_vetting','crisis','billing','school_admin','enrollment_decision']:
 loc('ND-L.parent-empty.'+audience,rpath,'potentialParentIds',audience,'[] with zero foreign resolution/autoload/effect','foreign port/factory trap must remain untouched',{'event':'$event','route':{'audience':audience}})
for audience in ['student','lesson','assignment']:
 loc('ND-L.parent-pending.'+audience,rpath,'potentialParentIds',audience,envelope('notifications.recipients.school_audience'),'before payload/audience/parents; zero counters',{'event':'$event','route':{'audience':audience}})
for audience in ['user','user_if_present','billing','school_admin','enrollment_decision','student','lesson','assignment','club_vetting','crisis']:
 loc('ND-L.resolve-pending.'+audience,rpath,'resolve',audience,envelope('notifications.recipients.resolve'),'entry before canonical AccountReader even for scalar recipients',{'event':'$event','route':{'audience':audience}})
loc('ND-L.club-gap',rpath,'resolve','club','With owner admission open and canonical/local declared doubles: existing unknown-audience LogicException; B5 gap stays','no invented club audience reader',{'event':'$event','route':{'audience':'club'}})
for key,expected,fixture in [('not-allowed',False,{'allowedChannels':['InApp'],'isCrisisFloor':False}),('crisis-inapp',True,{'allowedChannels':['InApp'],'isCrisisFloor':True})]:
 loc('ND-L.allowlist.'+key,'Modules/Notifications/src/Infrastructure/Policy/ChannelAllowlist.php','allows',key,expected,'local CategoryRegistry double provides valid definition, SettingsPort bound/contextual trap untouched',{'category':'NotificationCategory::Crisis','channel':'NotificationChannel::InApp' if expected else 'NotificationChannel::Email','schoolId':None,'definition':fixture})
for m in ['model','mechanism','settingKey','guards']:
 loc('ND-L.retention.'+m,'Modules/Notifications/src/Infrastructure/Lifecycle/NotificationRetentionPolicy.php',m,'metadata',{'model':'Notifications\\Domain\\Models\\Notification','mechanism':'detach-drop','settingKey':'ntf.retention_days','guards':['effective_retention','crisis_retention_floor']}[m],'construct with bound/contextual lazy real types; foreign factories untouched',{})
for m in ['definition','assertEmitter']:
 loc('ND-L.categories.'+m,'Modules/Notifications/src/Application/Categories/DatabaseCategoryRegistry.php',m,'local query','real local query trap, never successful synthetic ORM row','Eloquent connection resolver throws before DB access',{'category':'NotificationCategory::Enrollment','moduleShort':'cnt'} if m=='assertEmitter' else {'category':'NotificationCategory::Enrollment'})
loc('ND-L.preferences','Modules/Notifications/src/Application/ResolvePreferences.php','resolve','local query','real category then preference query trap; crisis InApp fallback preserved','SQL remains active; pure CategoryDefinition fixture only for category lookup',{'recipientId':'$id','category':'NotificationCategory::Crisis'})
loc('ND-L.inapp','Modules/Notifications/src/Infrastructure/Channels/InAppChannelDriver.php','deliver','local','finite-stable-key unchanged','no foreign resolution',{'delivery':'same valid NotificationDeliveryData as channel cases'})
loc('ND-L.driver-channel','Modules/Notifications/src/Infrastructure/Channels/UnconfiguredChannelDriver.php','channel','local','original enum identity','no foreign resolution',{'channel':'NotificationChannel::Push'})
loc('ND-L.producer-denial','Modules/Notifications/src/Application/Categories/TrustedNotificationProducer.php','forEvent','unauthorized caller','original LogicException before events.attest, no callback','EventRegistry factory trap untouched',{'event':'$event','operation':'counter closure','caller':'independent direct caller'})
loc('ND-L.producer-attested','Modules/Notifications/src/Application/Categories/TrustedNotificationProducer.php','module','already attested eventOwner','same attested module; no catalog lookup','local scope state only; previous owner restoration in finally nested/exceptions',{'eventOwner':'cnt'})
for name,path,first in [('relay','Modules/Notifications/src/Application/Notify.php','retryIntent'),('digest','Modules/Notifications/src/Application/Digest/DigestJob.php','Log::warning')]:
 loc('ND-A.catch.'+name,path,'relayCurrentTenant' if name=='relay' else 'deliverForCurrentTenant','nested collaborator throws actual App\\Runtime\\CapabilityUnavailable','same exception object escapes catch(Throwable); zero retry/log/success after throw','Inject unavailable inside try at real collaborator call; rethrow before '+first,{'setup':'only in declared doubles fixture, operation entry temporarily available; local DB stops remain traps outside explicit preeffect fixture'})
loc('ND-A.erasure-initial','Modules/Notifications/src/Infrastructure/Erasure/NotificationErasureHandler.php','erase','initial preference delete',envelope('notifications.lifecycle.erase'),'admission before line21 initial delete AND before forEachContext; no surrounding catch may swallow it',{'subjectUserId':'$id','deadline':None})
registrars=json.loads((OLD/'producer-registrars.json').read_text())['registrars']
for i,r in enumerate(registrars,1):
 r={**r,'sha256':sha(ROOT/r['path'])};loc('ND-A.foreign-helper.%02d'%i,'Modules/Notifications/src/Application/Categories/RegisterModuleCategories.php','register',r['class'],envelope('notifications.categories.synchronize'),'entry before ModuleCatalog::modules AND line19 is_subclass_of/class autoload/app/register; forbid foreign helper loads',{'catalog_candidate':r,'supplied_registry':'local query-free double','A1_helper':attr(r['path'])})
write('branch-map.json',{'count':len(local),'cases':local})
for c in cases:
 if c['invocation']=='actual_BoundMethod_named_dependency':
  c['inputs']={**c['inputs'],'named_dependency':{'job':'new corrected actual Notifications\\Application\\Digest\\DigestJob()'} if 'SendDigestCommand' in c['operation_record_id'] else {'notifications':'new corrected actual Notifications\\Application\\Notify(drivers: [])'}}
 if c['invocation']=='injected_dependencies_then_method':
  valid={}
  for r in parameters:
   if r['source']['path']!=c['source']['path'] or r['method']!='__construct':continue
   t=r['existing_fqn']
   if t=='array':valid[r['name']]={'value':[],'preserved':True}
   elif t=='Illuminate\\Contracts\\Container\\Container':valid[r['name']]={'value':'new Illuminate\\Container\\Container','trap':'make(NotificationBus) must never run'}
   elif t=='Notifications\\Application\\Digest\\DeterministicJitter':valid[r['name']]={'value':'new actual DeterministicJitter'}
   elif t.startswith('Notifications\\Application\\') or t=='Notifications\\Infrastructure\\Policy\\ChannelAllowlist':valid[r['name']]={'value':'new corrected actual '+t+'()','inert':True}
   else:valid[r['name']]={'value':None,'rule':'retain lazy foreign default; no unreviewed foreign executable object/declaration injection'}
  c['inputs']={**c['inputs'],'named_constructor_arguments':valid}
 c['expected_cli_exit']='nonzero ordinary framework exception rendering, no SUCCESS/Prepared/Relayed output' if c['invocation'] in ['registered_console_command','scheduler_command'] else None

write('case-map.json',{'status':'finite_specification_not_runtime_coverage','count':len(cases),'cases':cases})
coverage=[]
for cap,entry in caps.items():
 joined=[c['id'] for c in cases if c['capability']==cap]+[c['id'] for c in surfaces if c.get('capability')==cap]
 assert joined or cap=='notifications.files',cap
 coverage.append({'capability':cap,**entry,'expected':envelope(cap),'method_ids':[m['id'] for m in methods if m['capability']==cap],'default_ids':[d['id'] for d in default_rows if d['capability']==cap],'surface_ids':[s['id'] for s in surfaces if s.get('capability')==cap],'case_ids':joined,'disposition':'metadata_only_no_executable_File_seam' if cap=='notifications.files' else 'finite_pending_execution'})
write('capability-map.json',{'count':len(coverage),'capabilities':coverage})
inv=[{'path':str(p.relative_to(ROOT)),'sha256':sha(p)} for p in sorted((ROOT/'Modules/Notifications').rglob('*.php'))]
assert len(inv)==45
write('source-inventory.json',{'owner_php_count':len(inv),'files':inv,'contract_exports':23,'kernel_files':49,'A1_counts':{n:len(rs) for n,rs in ledgers.items()},'historical_inventory':str((OLD/'source-inventory.json').relative_to(ROOT)),'historical_not_current':True,'read_errors':'Five guessed missing file paths in exploratory cat calls, plus a no-result Kernel filename search; corrected via rg, not tests or evidence.'})
# Real type union signature prototypes generated from the exact proposed rows above.
php=['<?php','declare(strict_types=1);','require dirname(__DIR__,5)."/vendor/autoload.php";','use Illuminate\\Container\\Container;','final class NDStop extends RuntimeException {}']
for sig in constructors:
 ps=[]
 for r in sig['fixture_parameters']:
  if r['existing_fqn']=='array':ps.append('public array $'+r['name']+' = []')
  else:ps.append(('public ' if sig['method']=='__construct' else '')+'\\'+r['existing_fqn']+'|false|null $'+r['name']+' = null')
 if sig['method']=='__construct':php.append('final class '+sig['fixture_class']+' { public function __construct('+', '.join(ps)+') {} }')
 else:php.append('final class '+sig['fixture_class']+' { public function handle('+', '.join(ps)+'): int { if (isset($GLOBALS["ND_named_expected"]) && $'+sig['fixture_parameters'][0]['name']+' !== $GLOBALS["ND_named_expected"]) throw new LogicException("Named identity lost"); throw new NDStop("body_admission"); } }')
php.append('$rows=[]; $effects=0; $autoload=[]; spl_autoload_register(function(string $class) use (&$autoload): void { $autoload[]=$class; }, true, true);')
php.append('$map=json_decode(file_get_contents(__DIR__."/parameter-map.json"),true,512,JSON_THROW_ON_ERROR);')
php.append('''foreach ($map['signatures'] as $sig) {
    $class=$sig['fixture_class'];
    foreach (['unbound','bound','contextual'] as $mode) {
        $c=new Container; $effects=0; $before=count($autoload);
        foreach ($sig['fixture_parameters'] as $p) { if ($p['existing_fqn']==='array') continue;
            $factory=function() use (&$effects): never { ++$effects; throw new NDStop('early_resolution'); };
            if ($mode==='bound') $c->bind($p['existing_fqn'],$factory);
            if ($mode==='contextual') $c->when($class)->needs($p['existing_fqn'])->give($factory);
        }
        if ($sig['method']==='__construct') {
            $o=$c->build($class);
            foreach ($sig['fixture_parameters'] as $p) if ($o->{$p['name']}!==($p['existing_fqn']==='array'?[]:null)) throw new LogicException('Lost lazy default');
            $rows[]=['case'=>$class.'.build.'.$mode,'effects'=>$effects,'autoload_attempts'=>array_slice($autoload,$before),'default_values_preserved'=>true];
        } else {
            try {$c->call([new $class,'handle']); throw new LogicException('No admission');} catch(NDStop $e) {
                if ($e->getMessage()!=='body_admission') throw $e;
                $rows[]=['case'=>$class.'.BoundMethod.'.$mode,'effects'=>$effects,'autoload_attempts'=>array_slice($autoload,$before),'envelope'=>$e->getMessage()];
            }
        }
        if ($effects!==0 || array_filter(array_slice($autoload,$before), fn(string $f): bool => in_array(explode(chr(92), $f)[0], ['Identity','Journal','Clubs','Platform','Notifications'], true))) throw new LogicException('Eager real-type resolution/foreign autoload: '.json_encode(end($rows)));
    }
}
// Exact named real collaborator and array injection in actual proposed constructor shapes.
$c=new Container; $jitter=new Notifications\\Application\\Digest\\DeterministicJitter;
$o=$c->make(NDCorrectionDigestJob::class,['jitter'=>$jitter]);
if ($o->jitter!==$jitter) throw new LogicException('Lost named jitter');
$rows[]=['case'=>'DigestJob.named_real_jitter','identity_preserved'=>true];
$drivers=['inapp'=>new Notifications\\Infrastructure\\Channels\\InAppChannelDriver];
$o=$c->make(NDCorrectionNotify::class,['drivers'=>$drivers]);
if ($o->drivers!==$drivers) throw new LogicException('Lost named driver map');
$rows[]=['case'=>'Notify.named_real_driver_map','identity_preserved'=>true];
$container=new Container; $o=$c->make(NDCorrectionTransferNotifier::class,['container'=>$container]);
if ($o->container!==$container) throw new LogicException('Lost named real container');
$rows[]=['case'=>'TransferNotifier.named_real_container','identity_preserved'=>true];
// Actual real command collaborator, supplied without invoking its original constructor.
$job=(new ReflectionClass(Notifications\\Application\\Digest\\DigestJob::class))->newInstanceWithoutConstructor();
$GLOBALS['ND_named_expected']=$job;
try {$c->call([new NDCorrectionSendDigestCommand,'handle'],['job'=>$job]);} catch(NDStop $e) { if($e->getMessage()!=='body_admission') throw $e; $rows[]=['case'=>'SendDigestCommand.named_actual_DigestJob','identity_accepted'=>true]; }
unset($GLOBALS['ND_named_expected']);
$operations=json_decode(file_get_contents(__DIR__."/capability-map.json"),true,512,JSON_THROW_ON_ERROR);
$capabilities=[]; foreach($operations['capabilities'] as $entry) $capabilities[$entry['capability']]=['available'=>false,'owner'=>$entry['owner'],'reason'=>$entry['reason']];
$manifest=new App\\Runtime\\CompositionManifest(new App\\Runtime\\RuntimeSelection(['runtime'=>'notifications','composition'=>['capabilities'=>$capabilities]]));
class_exists(App\\Runtime\\CapabilityUnavailable::class);
$expected=[]; foreach($operations['capabilities'] as $op) $expected[$op['capability']]=$op['expected'];
$defaultMap=json_decode(file_get_contents(__DIR__."/default-map.json"),true,512,JSON_THROW_ON_ERROR);
foreach($defaultMap['defaults'] as $entry) {
    foreach(['exact','alias','contextual'] as $mode) {
        $c=new Container; $effects=0; $before=count($autoload); $target=$entry['target']; $lookup=$target;
        $factory=function() use (&$effects): never {++$effects; throw new LogicException('Foreign/default factory ran');};
        $c->bind($target,$factory);
        if($mode==='alias') {$lookup='nd.alias'; $c->alias($target,$lookup);}
        if($mode==='contextual') { $host='NDGuardContext'.str_replace('-', '', $entry['id']); eval('final class '.$host.' { public function __construct(public '.chr(92).$target.' $dependency) {} }'); $c->when($host)->needs($target)->give($factory); }
        $c->beforeResolving(function(string $abstract) use ($target,$entry,$manifest): void {if($abstract===$target) $manifest->requireCapability($entry['capability']);});
        $c->beforeResolving('NDNeverKnownTypedCallback',function(): never {throw new LogicException('Typed callback ran');});
        try {if($mode==='contextual') $c->build($host); else $c->make($lookup); throw new LogicException('No unavailable');} catch(App\\Runtime\\CapabilityUnavailable $e) {
            if($e->operation!==$entry['capability']) throw new LogicException('Wrong operation');
            if($e->envelope()!==$expected[$entry['capability']]) throw new LogicException('Wrong envelope');
            if($effects!==0 || count($autoload)!==$before) throw new LogicException('Effect before admission');
            $rows[]=['case'=>$entry['id'].'.guard.'.$mode,'effects'=>$effects,'autoload_attempts'=>[],'envelope'=>$e->envelope(),'contextual_rule'=> $mode==='contextual'?'real contextual NamedType host build reaches target global gate before contextual factory':null];
        }
    }
}
echo json_encode(['status'=>'exact_real_type_signature_mechanism_only_not_owner_execution' ,'php'=>PHP_VERSION,'case_count'=>count($rows),'cases'=>$rows,'database'=>false,'network'=>false,'provider_invoked'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
''')
(OUT/'signature-probe.php').write_text('\n'.join(php))
print(json.dumps({'status':'finite_correction_written','capabilities':len(caps),'defaults':len(default_rows),'methods':len(methods),'parameters':len(parameters),'signatures':len(constructors),'execution_cases':len(cases),'surface_cases':len(surfaces),'branch_cases':len(local),'owner_php':len(inv)}))

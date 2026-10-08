from pathlib import Path
import hashlib,json,re
ROOT=Path(__file__).resolve().parents[5]
OUT=Path(__file__).parent
path=ROOT/'architecture/composition/government.json'
j=json.loads(path.read_text());roles=['http','worker','scheduler','console']
records=[r for r in j['records'] if r['kind'] in {'provider','migration','package'} and not r['id'].endswith('GovPanelProvider')
 and r['id']!='government.package.opis.json-schema' and not(r['kind']=='migration'and r['source']['path'].startswith('vendor/'))]
caps={}
provider='Government\\GovernmentServiceProvider';p='Modules/Government/src/GovernmentServiceProvider.php'
source=lambda p,line=None:dict(path=p,sha256=hashlib.sha256((ROOT/p).read_bytes()).hexdigest(),**({'line':line}if line else {}))
for r in records:r['source']=source(r['source']['path'])
for r in records:
 if r['target']=='AzGuard\\AzGuardServiceProvider':r['depends_on']=['government.provider.Government']
def add(id,kind,target,file=p,processes=roles,cap=None,disposition=None,a1=None,**fields):
 r=dict(id='government.'+id,a1_ids=a1 or [],kind=kind,processes=processes,target=target,source=source(file),disposition=disposition or ('pending_capability'if cap else'active'),capability=cap,depends_on=[],**fields)
 records.append(r);return r
def callback(file,needle):
 lines=(ROOT/file).read_text().splitlines();return source(file,next(i for i,l in enumerate(lines,1)if needle in l))
pending={
 'government.vetting.execute':('government','B_C_vetting_dependencies_pending'),
 'government.vetting.guard_expiry':('platform','B4_settings_protocol_pending'),
 'government.aggregate.settings':('platform','B4_settings_protocol_pending'),
 'government.settings.school_reference':('school','C2_school_reference_projection_pending'),
 'government.files.verification_visibility':('files','B3_files_capability_protocol_pending'),
 'government.lifecycle.staff_retention':('platform','B4_retention_protocol_pending'),
 'government.lifecycle.staff_erasure':('government','B4_owner_erasure_protocol_pending'),
 'government.school.daily_projection':('school','C2_school_aggregate_projection_pending'),
 'government.school.contingent_projection':('school','C2_contingent_projection_pending'),
 'government.identity.ministry_context':('identity','B2_principal_protocol_pending'),
 'government.dashboard.read':('government','C2_authorized_dashboard_protocol_pending'),
 'government.contingent.export':('government','C2_authorized_export_protocol_pending'),
 'government.jurisdiction.change':('government','C2_jurisdiction_outbox_protocol_pending'),
 'government.membership.expire':('government','B_C_membership_expiry_protocol_pending'),
 'government.notifications.category':('notifications','B_C_category_registration_protocol_pending'),
 'government.perimeter.discovery':('government','C2_perimeter_reference_manifest_pending'),
}
for cap,(owner,reason) in pending.items():caps[cap]=dict(available=False,owner=owner,reason=reason)
caps['government.business']=dict(available=False,owner='government',reason='Owner business protocols and integration acceptance pending.')
ops=(ROOT/'Modules/Government/src/Infrastructure/Composition/GovernmentOperations.php').read_text()
operation_map={a.replace('\\\\','\\'):b for a,b in re.findall(r"'([^']+)' => '([^']+)'",ops)}
text=(ROOT/p).read_text();uses={a or f.split('\\')[-1]:f for f,a in re.findall(r'^use ([\w\\]+)(?: as (\w+))?;',text,re.M)}
def resolve(n):
 if n.startswith('\\'):return n.lstrip('\\')
 h,sep,t=n.partition('\\');return uses[h]+sep+t if h in uses else 'Government\\'+n
a1=json.loads((ROOT/'architecture/manifests/registrations.json').read_text())['registrations']
for method,a,c in re.findall(r'\$this->app->(bind|scoped|singleton)\((?:abstract: )?([\w\\]+)::class(?:, (?:concrete: )?([\w\\]+)::class)?\)',text):
 abstract=resolve(a);concrete=resolve(c or a)
 ids=[x['id'] for x in a1 if x['category']=='container_binding' and x['source']['path']==p and abstract in x.get('class_references',[])]
 add('binding.'+abstract.replace('\\','.'),'binding',abstract,abstract=abstract,concrete=concrete,lifetime=method,provider=provider,cap=operation_map.get(abstract),a1=ids)
add('binding.PayloadSchemaValidator','binding','Government\\Domain\\Reporting\\Schema\\PayloadSchemaValidator',abstract='Government\\Domain\\Reporting\\Schema\\PayloadSchemaValidator',concrete='Government\\Domain\\Reporting\\Schema\\PayloadSchemaValidator',lifetime='singleton',provider=provider,a1=['registration-9498621f122591a867ef'])
add('binding.grant_source_tag','binding','azguard.grant_sources',abstract='azguard.grant_sources',concrete='Government\\Authorization\\MinistryContextualRoleGrantSource',provider=provider,disposition='declaration_only',reason='The actual tag shares the selected owner singleton; not a second service binding.')
add('config.azguard','config','az-guard',file='Modules/Government/config/az-guard.php',path='Modules/Government/config/az-guard.php',provider=provider)
add('provider.GovPanelProvider','provider','Government\\Authorization\\GovPanelProvider',file='Modules/Government/src/Authorization/GovPanelProvider.php',provider='Government\\Authorization\\GovPanelProvider',registration_mode='nested')
recipe=json.loads((OUT/'detail-common-move-recipes.json').read_text());records.append(recipe['government_package_record'])
for subject,model,definition,ids in [
 ('gov_vetting','MinistryStaffVerification','transitions',['registration-32d990b98059ae7f3603','registration-d5292484dfa2fd3c7786']),
 ('gov_membership','MinistryStaff','membershipTransitions',['registration-d52953d9d6dee37c8d30']),
 ('gov_vetting.submit','MinistryStaffVerification','creation',['registration-5e063824b9ebadd40f17']),
]:add('fsm.'+subject,'fsm',subject,model='Government\\Domain\\Models\\'+model,definition='Government\\Domain\\Fsm\\MinistryVettingMachine::'+definition,provider=provider,a1=ids)
add('attachment.MinistryStaffVerification','attachment','Government\\Domain\\Models\\MinistryStaffVerification',provider=provider,disposition='active',cap='government.files.verification_visibility',a1=['registration-0506787fde445aa10707'],callbacks={'visibility':callback(p,'visibility: function ()'),'archive_policy':None,'named_file_references':None})
for level in ['country','region']:
 add('settings.scope.'+level,'settings','scope:'+level,provider=provider,callbacks={'authorize':callback(p,'authorize: function')},a1=['registration-f68b6efd9ea0afb3017b'] if level=='country' else [])
add('settings.parents.region','settings','parents:region',provider=provider,callbacks={'parents':callback(p,"parents: function")},a1=['registration-16bf2e60bcecbb918e1d'])
for alias,model in [('org_countries','Country'),('org_ministries','Ministry'),('org_regions','Region')]:add('morph.'+alias,'morph',alias,provider=provider,**{'class':'Government\\Domain\\Models\\'+model},a1=['registration-cc44c6d446b348df988b'] if model=='Country' else [])
add('handler.connection_sql_guard','handler','government.connection_established_sql_guard',provider=provider,event='Illuminate\\Database\\Events\\ConnectionEstablished',event_semantics='class',callbacks={'listener':callback(p,'Event::listen(ConnectionEstablished::class, function')},a1=['registration-51c570013bbc6fabe484','registration-8891e3090985a696fce3'])
add('schedule.membership_expiry','schedule','Government\\Domain\\Ministry\\Jobs\\ExpireMinistryMembershipsJob',processes=['scheduler'],provider=provider,command='Government\\Domain\\Ministry\\Jobs\\ExpireMinistryMembershipsJob',expression='0 0 * * *',cap='government.membership.expire',a1=['registration-48b855c14fa86abfe7ac'])
add('job.membership_expiry','job','Government\\Domain\\Ministry\\Jobs\\ExpireMinistryMembershipsJob',provider=provider,cap='government.membership.expire',**{'class':'Government\\Domain\\Ministry\\Jobs\\ExpireMinistryMembershipsJob'},a1=['registration-a3e5ddf4eaeeaa06fe0d'])
for id,target,model,cap,ids in [
 ('policy.MinistryStaff','Government\\Domain\\Lifecycle\\MinistryStaffRetentionPolicy','MinistryStaff','government.lifecycle.staff_retention',['registration-1f793f171f56cb1c0dcd']),
 ('erasure.gov_ministry_staff','gov_ministry_staff','MinistryStaff','government.lifecycle.staff_erasure',['registration-f78d8e627efadf275abc']),
 ('erasure.gov_staff_verifications','gov_staff_verifications','MinistryStaffVerification',None,['registration-7f8bc2f86d0c1f18ad33']),
 ('erasure.gov_showcase_vitrine','gov_showcase_vitrine','GovMinistrySchoolStatsDaily',None,['registration-9a846371b6fec526d6fc'])
]:add('lifecycle.'+id,'lifecycle',target,provider=provider,model='Government\\Domain\\Models\\'+model,cap=cap,disposition='active',a1=ids)
# Preserve existing package-specific registrations/commands; they use the same locked package closure.
identity=json.loads((ROOT/'architecture/composition/identity.json').read_text())
for r in identity['records']:
 if r['source']['path'].startswith('vendor/axioma-studio/azguard-') and r['kind'] not in {'provider','package'}:
  r=json.loads(json.dumps(r));r['id']=r['id'].replace('identity.','government.',1);r['a1_ids']=[]
  if r.get('capability'):
   old=r['capability'];r['capability']=old.replace('identity.','government.',1);caps[r['capability']]={**identity['capabilities'][old],'owner':'government'}
  r['source']=source(r['source']['path']);records.append(r)
j['records']=records;j['capabilities']=caps
path.write_text(json.dumps(j,ensure_ascii=False,indent=2)+'\n')
mapped={id:r['id'] for r in records for id in r['a1_ids']}
ledger=[]
for old in [x for x in a1 if x.get('consumer_module')=='Government']:
 entry=dict(a1_id=old['id'],historical_source=old['source'],current_source=source(old['source']['path']),category=old['category'])
 if old['id'] in mapped:entry.update(disposition='actual_registration',record=mapped[old['id']])
 elif old['id']=='registration-77cc1eee34b83d88f7ab':entry.update(disposition='absent_conditional_path',reason='No Government routes.php exists; no route invented.')
 elif old['id']=='registration-d2b55cacfa90fafebd94':entry.update(disposition='lexical_false_positive',reason='Carbon::instance is a value conversion, not a container binding.')
 elif old['category'].startswith('event_'):entry.update(disposition='pending_event_schema_or_consumer_loader',reason='Metadata/class declaration remains; actual accepted common event loader pending.')
 else:entry.update(disposition='deferred_source_site',reason='Exact AST/body or nested registration witness needs final staged semantic gate; this A1 candidate is not itself an active registration.')
 ledger.append(entry)
(OUT/'a1-dispositions.pending.json').write_text(json.dumps({'status':'complete85_A1_candidate_dispositions_final_AST_source_gate_pending','entries':ledger},ensure_ascii=False,indent=2)+'\n')
print(json.dumps({'records':len(records),'a1_mapped':len(mapped),'a1_disposed':len(ledger),'caps':len(caps)}))

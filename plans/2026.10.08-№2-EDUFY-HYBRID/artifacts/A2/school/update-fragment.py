from pathlib import Path
import json,hashlib,re
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent;path=ROOT/'architecture/composition/school.json';j=json.loads(path.read_text());roles=['http','worker','scheduler','console'];records=[r for r in j['records'] if r['kind'] in {'provider','migration','package'} and r['id']!='school.provider.AppPanelProvider' and not(r['kind']=='migration'and r['target'].startswith('vendor/'))];caps=j['capabilities'];source=lambda p,line=None:dict(path=p,sha256=hashlib.sha256((ROOT/p).read_bytes()).hexdigest(),**({'line':line}if line else {}))
for r in records:r['source']=source(r['source']['path'])
def add(id,kind,target,p,processes=roles,cap=None,**fields):
 records.append(dict(id='school.'+id,a1_ids=[],kind=kind,processes=processes,target=target,source=source(p),disposition='pending_capability'if cap else'active',capability=cap,depends_on=[],**fields))
 if cap:caps[cap]={'available':False,'owner':'school','reason':'B_C_owner_protocol_pending'}
def callback(p,needle):
 lines=(ROOT/p).read_text().splitlines();return source(p,next(i for i,l in enumerate(lines,1)if needle in l))
# Actual bindings have a finite exact concrete target, including the moved school authorization owner.
for module in j['modules']:
 p=f'Modules/{module}/src/{module}ServiceProvider.php';text=(ROOT/p).read_text();provider=module+'\\'+module+'ServiceProvider';uses={a or f.split('\\')[-1]:f for f,a in re.findall(r'^use ([\w\\]+)(?: as (\w+))?;',text,re.M)}
 def resolve(n):
  if n.startswith('\\'):return n.lstrip('\\')
  h,sep,t=n.partition('\\');return uses[h]+sep+t if h in uses else module+'\\'+n
 for method,a,c in re.findall(r'\$this->app->(bind|scoped|singleton)\((?:abstract: )?([\w\\]+)::class(?:, (?:concrete: )?([\w\\]+)::class)?\)',text):
  if not c:c=a
  add('binding.'+resolve(a).replace('\\','.'),'binding',resolve(a),p,abstract=resolve(a),concrete=resolve(c),lifetime=method,provider=provider)
for a,c in [('AzGuard\\Contracts\\PermissionLayer','SchoolOrg\\Infrastructure\\Authorization\\MembershipPermissionLayer'),('Identity\\Contracts\\SchoolPermissionReader','SchoolOrg\\Infrastructure\\Authorization\\MembershipPermissionReader'),('SchoolOrg\\Infrastructure\\Authorization\\MembershipRoleSource','SchoolOrg\\Infrastructure\\Authorization\\MembershipRoleSource')]:add('binding.authorization.'+a.replace('\\','.'),'binding',a,'Modules/SchoolOrg/src/SchoolOrgServiceProvider.php',cap='school.identity_account_validation',abstract=a,concrete=c,lifetime='scoped',provider='SchoolOrg\\SchoolOrgServiceProvider')
p='Modules/SchoolOrg/src/SchoolOrgServiceProvider.php';provider='SchoolOrg\\SchoolOrgServiceProvider'
add('config.azguard','config','az-guard','Modules/SchoolOrg/config/az-guard.php',path='Modules/SchoolOrg/config/az-guard.php',provider=provider)
add('provider.AppPanelProvider','provider','SchoolOrg\\Infrastructure\\Authorization\\AppPanelProvider','Modules/SchoolOrg/src/Infrastructure/Authorization/AppPanelProvider.php',registration_mode='nested',provider='SchoolOrg\\Infrastructure\\Authorization\\AppPanelProvider')
for target,key,needle in [('parents:school','parents','parents: function'),('scope:network','authorize','registerScope(level: $level, authorize: function'),('scope:school_type','authorize','registerScope(level: $level, authorize: function'),('scope:class','authorize',"authorize: fn (?string $id, ?string $schoolId, bool $platform): bool => $platform || SchoolClass"),('scope:class_subject','authorize',"authorize: fn (?string $id, ?string $schoolId, bool $platform): bool => $platform || ClassSubject")]:add('settings.'+target.replace(':','.'),'settings',target,p,provider=provider,callbacks={key:callback(p,needle)})
for module,types in [('Contingent',['EnrollmentOrder','EducationDocument','StaffVerification']),('Journal',['FinalizedStatement','Submission','AbsenceEpisode'])]:
 p=f'Modules/{module}/src/{module}ServiceProvider.php';provider=module+'\\'+module+'ServiceProvider'
 for t in types:
  if module=='Contingent':visibility=callback(p,'visibility: function ()')if t=='StaffVerification'else callback(p,'$visibility = function ()');archive=None;refs=callback(p,'namedFileReferences: function')if t=='EnrollmentOrder'else None
  else:visibility=callback(p,'$statementPolicy = function ()')if t=='FinalizedStatement'else callback(p,'$visibility = function ()');archive=visibility if t=='FinalizedStatement'else callback(p,'$archive = function ()')if t=='Submission'else None;refs=None
  add('attachment.'+t,'attachment',module+'\\Domain\\Models\\'+t,p,provider=provider,callbacks={'visibility':visibility,'archive_policy':archive,'named_file_references':refs})
for mod,contour in [('SchoolOrg','org_archive'),('Contingent','idt_archive'),('Timetable','sch_archive'),('Journal','jrn_archive'),('Analytics','jrn_parent_digest')]:add('lifecycle.'+contour,'lifecycle',contour,f'Modules/{mod}/src/{mod}ServiceProvider.php',provider=mod+'\\'+mod+'ServiceProvider')
for mod,t in [('Journal','FinalizedStatement'),('Journal','Mark'),('Analytics','ParentDigest')]:add('lifecycle.policy.'+t,'lifecycle',mod+'\\Domain\\Models\\'+t,f'Modules/{mod}/src/{mod}ServiceProvider.php',model=mod+'\\Domain\\Models\\'+t,provider=mod+'\\'+mod+'ServiceProvider')
for subject,model in [('expulsion','Contingent\\Domain\\Models\\StudentExpulsion'),('class_transfer','Contingent\\Domain\\Models\\ClassTransfer'),('class_group_membership','SchoolOrg\\Domain\\Models\\ClassGroupMember'),('transfer','Contingent\\Domain\\Models\\StudentTransfer'),('leave','Contingent\\Domain\\Models\\SchoolEnrollment'),('leave_episode','Contingent\\Domain\\Models\\EnrollmentLeave'),('promotion','Contingent\\Domain\\Models\\StudentEnrollment'),('education_form','Contingent\\Domain\\Models\\SchoolEnrollment'),('attestation','Contingent\\Domain\\Models\\StudentEnrollment'),('vetting','Contingent\\Domain\\Models\\StaffVerification'),('submission','Journal\\Domain\\Models\\Submission')]:
 mod='Journal'if subject=='submission'else'Contingent';add('fsm.'+subject,'fsm',subject,f'Modules/{mod}/src/{mod}ServiceProvider.php',model=model,provider=mod+'\\'+mod+'ServiceProvider')
for module,base,cap in [('Contingent','ExpirePrescreenHoldCommand','school.contingent.expire_prescreen_holds'),('Contingent','RunTransitionDetectorsCommand',None),('Analytics','BackfillCommand','school.analytics.backfill')]:
 p=f'Modules/{module}/src/Presentation/Console/{base}.php';signature=re.search(r"protected \$signature = '(.*?)';",(ROOT/p).read_text(),re.S)[1];add('command.'+base,'command',signature.split()[0],f'Modules/{module}/src/{module}ServiceProvider.php',processes=['console'],cap=cap,provider=module+'\\'+module+'ServiceProvider',**{'class':module+'\\Presentation\\Console\\'+base,'signature':signature})
# Existing package descriptors are exact technical source, same admitted package versions.
identity=json.loads((ROOT/'architecture/composition/identity.json').read_text())
for r in identity['records']:
 if r['source']['path'].startswith('vendor/axioma-studio/azguard-')and r['kind']not in {'provider','package'}:
  r=json.loads(json.dumps(r));r['id']=r['id'].replace('identity.','school.',1);r['a1_ids']=[]
  if r.get('capability'):r['capability']=r['capability'].replace('identity.','school.',1);caps[r['capability']]={**identity['capabilities'][r['capability'].replace('school.','identity.',1)],'owner':'school'}
  records.append(r)
for p in ROOT.glob('Modules/*/src/**/*.php'):
 if p.relative_to(ROOT).parts[1]not in j['modules']:continue
 for cap in re.findall(r"requireCapability\('([^']+)'\)",p.read_text()):caps[cap]={'available':False,'owner':'school','reason':'B_C_owner_protocol_pending'}
a1=json.loads((ROOT/'architecture/manifests/registrations.json').read_text())['registrations']
for record in records:
 if record['kind']=='binding':
  record['a1_ids']=[old['id'] for old in a1 if old['category']=='container_binding'and old['source']['path']==record['source']['path']and record['abstract']in old.get('class_references',[])]
foreign={'Platform\\Contracts\\LifecycleSchoolDirectory','Identity\\Contracts\\SchoolMembershipReader','Identity\\Contracts\\CrisisStakeholderReader','Identity\\Contracts\\SchoolPermissionReader','AiCore\\Contracts\\HomeworkIntegrityScan','AiCore\\Contracts\\DictatedBehaviorNotePort'}
pending=[]
for record in records:
 if record['kind']=='binding'and record['abstract']in foreign:
  file=ROOT/record['source']['path'];lines=file.read_text().splitlines();base=record['abstract'].split('\\')[-1]
  line=next((i for i,l in enumerate(lines,1)if base+'::class' in l and ('bind('in l or 'scoped('in l or 'foreach ('in l)),None)
  record['source']['line']=line
  pending.append({'status':'pending_exact_export_declaration_unattributed','registration':record,'provider_scope':'all four school roles','active_compiled_fragment':False,'reason':'Actual provider string registration retained; absent foreign declaration is not closed/attributed. Exact reviewed export closure pending.'})
(OUT/'pending-binding-declarations.json').write_text(json.dumps({'status':'incomplete_owner_fragment_no_full_trace_equality','bindings':pending,'make_gap_receipt':'foreign-interface-gap.json'},indent=2)+'\n')
records=[r for r in records if not(r['kind']=='binding'and r['abstract']in foreign)]
j['records']=records;path.write_text(json.dumps(j,ensure_ascii=False,indent=2)+'\n');print(json.dumps({'records':len(records),'capabilities':len(caps),'source_status':'pending','root_school_schedules':'pending_actual_registration'}))

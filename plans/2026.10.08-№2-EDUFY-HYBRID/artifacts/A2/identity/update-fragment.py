from pathlib import Path
import json,hashlib,re
ROOT=Path(__file__).resolve().parents[5]
path=ROOT/'architecture/composition/identity.json'
j=json.loads(path.read_text());records=[x for x in j['records'] if x['id'] in {'identity.provider.Identity','identity.config.Identity.auth','identity.migrations.Identity','identity.package.axioma-studio.azguard-core','identity.provider.AzGuard.AzGuardServiceProvider','identity.package.axioma-studio.azguard-context','identity.provider.AzGuard.Context.AzGuardContextServiceProvider'}]
provider='Identity\\IdentityServiceProvider';provider_path='Modules/Identity/src/IdentityServiceProvider.php'
source=lambda p,line=None:dict(path=p,sha256=hashlib.sha256((ROOT/p).read_bytes()).hexdigest(),**({'line':line} if line else {}))
all_roles=['http','worker','scheduler','console']
def add(id,kind,target,p,roles=all_roles,cap=None,**fields):
 r=dict(id='identity.'+id,a1_ids=[],kind=kind,processes=roles,target=target,source=source(p),disposition='pending_capability' if cap else 'active',capability=cap,depends_on=[],provider=fields.pop('provider',provider),**fields);records.append(r);return r
for r in records:
 r['source']=source(r['source']['path'])
 if r['kind']=='migration':r['processes']=['console']
for panel in ['AdminPanelProvider','ApiPanelProvider']:
 name='Identity\\Infrastructure\\Authorization\\'+panel
 add('provider.'+panel,'provider',name,'Modules/Identity/src/Infrastructure/Authorization/'+panel+'.php',registration_mode='nested',provider=name)
add('config.azguard','config','az-guard','Modules/Identity/config/az-guard.php',path='Modules/Identity/config/az-guard.php')
s=(ROOT/provider_path).read_text();uses={}
for fq,alias in re.findall(r'^use ([\\\w]+)(?: as (\w+))?;',s,re.M):uses[alias or fq.split('\\')[-1]]=fq
def resolve(x):return uses.get(x,('Identity\\'+x) if x.startswith(('Contracts\\','Infrastructure\\','Application\\')) else x)
pending={'Identity\\Application\\Authorization\\ExplicitSchoolContextResolver':'identity.school_context','Identity\\Application\\Onboarding\\SettingsSchoolOnboardingService':'identity.school_onboarding','Identity\\Application\\Consents\\PrivacyReviewAuthorizer':'identity.privacy_review','Identity\\Application\\Bootstrap\\AuthorizeSchoolCreation':'identity.school_creation','Identity\\Application\\Users\\MergeDuplicateAccounts':'identity.account_merge','Identity\\Application\\Authorization\\AuditedContingentRead':'identity.audited_school_read'}
a1=json.loads((ROOT/'architecture/manifests/registrations.json').read_text())['registrations']
seen=set()
for match in re.finditer(r'\$this->app->(bind|scoped)\((?:abstract: )?([\\\w]+)::class, (.*?)(?:\);\n)',s,re.S):
 method,rawabstract,args=match.groups();abstract=resolve(rawabstract)
 if 'function ():' in args:
  target=re.search(r'(?:build\(([\\\w]+)::class|new ([\\\w]+)\()',s[match.start():]);concrete=resolve(target.group(1) or target.group(2))
 else:
  concrete=resolve(re.search(r'(?:concrete: )?([\\\w]+)::class',args).group(1))
 if (abstract,concrete) in seen:continue
 seen.add((abstract,concrete));r=add('binding.'+abstract.replace('\\','.'),'binding',abstract,provider_path,cap=pending.get(concrete),abstract=abstract,concrete=concrete,lifetime='scoped' if method=='scoped' else 'bind')
 for old in a1:
  if old['source']['path']==provider_path and old['category']=='container_binding' and re.search(r'\b'+re.escape(rawabstract)+r'\s*::',old.get('expression','')):r['a1_ids'].append(old['id'])
line=next(i for i,x in enumerate(s.splitlines(),1) if 'registerScope(' in x)
add('settings.user','settings','scope:user',provider_path,callbacks={'authorize':source(provider_path,line)})
add('lifecycle.erasure','lifecycle','identity',provider_path)
capabilities=j['capabilities'];capabilities.update({k:{'available':False,'owner':'identity','reason':'B2_owner_protocol_pending'} for k in pending.values()})
for cap,owner,reason in [('identity.school_memberships','school','B2_C1_membership_protocol_pending'),('identity.school_permissions','school','B2_C1_permission_protocol_pending'),('identity.consent_audit','platform','B1_B4_owner_audit_protocol_pending'),('identity.authorization_grants','identity','B2_owner_grant_scope_pending'),('identity.authorization_tooling','identity','B2_owner_tooling_scope_pending')]:capabilities[cap]=dict(available=False,owner=owner,reason=reason)
core='vendor/axioma-studio/azguard-core/src/AzGuardServiceProvider.php';context='vendor/axioma-studio/azguard-context/src/AzGuardContextServiceProvider.php'
for p in (core,context):
 text=(ROOT/p).read_text();imports={x.split('\\')[-1]:x for x in re.findall(r'^use ([\\\w]+);',text,re.M)};pkgprovider='AzGuard\\AzGuardServiceProvider' if p==core else 'AzGuard\\Context\\AzGuardContextServiceProvider'
 match=re.search(r'\$this->commands\(\[(.*?)\]\);',text,re.S)
 for basename in re.findall(r'(\w+)::class',match[1]):
  fq=imports[basename];f=(p.rsplit('/',1)[0]+'/Commands/'+basename+'.php');txt=(ROOT/f).read_text();signature=re.search(r"protected \$signature = '(.*?)';",txt,re.S).group(1);name=signature.split()[0];safe=basename in ('DoctorCommand','CatalogListCommand','CatalogValidateCommand','ListPermissionsCommand');cap=None if safe else 'identity.authorization.'+name.replace(':','.').replace('-','_')
  if cap:capabilities[cap]=dict(available=False,owner='identity',reason='B2_owner_tooling_scope_pending' if basename.startswith(('Make','Install')) else 'B2_owner_grant_scope_pending')
  add('command.'+basename,'command',name,p,roles=['console'],cap=cap,class_=fq) if False else None
  add('command.'+basename,'command',name,p,roles=['console'],cap=cap,provider=pkgprovider,**{'class':fq,'signature':signature})
 if p==core:
  middleware=[('azguard.roles','AzGuard\\Http\\Middleware\\LoadAzGuardRoles'),('azguard.panel','AzGuard\\Http\\Middleware\\SetCurrentPanel'),('azguard.check','AzGuard\\Http\\Middleware\\CheckAccess'),('azguard.grant','AzGuard\\Http\\Middleware\\CheckDirectGrant'),('azguard.panel_check','AzGuard\\Http\\Middleware\\PanelCheckAccess'),('check.access','AzGuard\\Http\\Middleware\\CheckAccess')]
 else:middleware=[('azguard.context','AzGuard\\Context\\Middleware\\SetAuthorizationContext')]
 for alias,fq in middleware:add('middleware.'+alias,'middleware',alias,p,provider=pkgprovider,**{'class':fq})
 if p==core:add('migration.azguard','migration','vendor/axioma-studio/azguard-core/database/migrations',p,provider=pkgprovider,path='vendor/axioma-studio/azguard-core/database/migrations')
add('ability.direct-grant','ability','direct-grant',core,provider='AzGuard\\AzGuardServiceProvider',**{'class':'AzGuard\\Auth\\DirectGrantPolicy','method':'check'})
for event,p,line,pkgprovider,semantics in [
 ('Laravel\\Octane\\Events\\RequestReceived',core,208,'AzGuard\\AzGuardServiceProvider','symbolic'),
 ('Illuminate\\Queue\\Events\\JobProcessing',core,222,'AzGuard\\AzGuardServiceProvider','class'),
 ('AzGuard\\Events\\GrantGiven',core,316,'AzGuard\\AzGuardServiceProvider','class'),
 ('AzGuard\\Events\\GrantRevoked',core,316,'AzGuard\\AzGuardServiceProvider','class'),
 ('AzGuard\\Events\\RoleAttached',core,323,'AzGuard\\AzGuardServiceProvider','class'),
 ('AzGuard\\Events\\RoleDetached',core,323,'AzGuard\\AzGuardServiceProvider','class'),
 ('AzGuard\\Context\\Events\\ContextGrantGiven',context,121,'AzGuard\\Context\\AzGuardContextServiceProvider','class'),
 ('AzGuard\\Context\\Events\\ContextGrantRevoked',context,121,'AzGuard\\Context\\AzGuardContextServiceProvider','class')]:
 add('handler.'+event.replace('\\','.'),'handler',event,p,provider=pkgprovider,event=event,event_semantics=semantics,callbacks={'listener':source(p,line)})
capabilities.pop('identity.authorization_grants',None);capabilities.pop('identity.authorization_tooling',None)
j['records']=records;path.write_text(json.dumps(j,ensure_ascii=False,indent=2)+'\n')
print(json.dumps({'status':'owner_fragment_pending_common_binding_and_full_source_gate','records':len(records),'commands':len([r for r in records if r['kind']=='command']),'binding_count':len([r for r in records if r['kind']=='binding'])}))

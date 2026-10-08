from pathlib import Path
import json,re
OUT=Path(__file__).parent;ROOT=OUT.parents[4]
src=json.loads((OUT/'source-methods.json').read_text())
for row in src.values():
 row['methods']=row['methods'] or {}
 row['properties']=row['properties'] or {}
owned={'SchoolOrg','Contingent','Timetable','Journal','Analytics'}
local={
 'Identity\\Contracts\\SchoolMembershipReader':'Contingent\\Infrastructure\\SchoolMembershipEloquentReader',
 'Identity\\Contracts\\SchoolPermissionReader':'SchoolOrg\\Infrastructure\\Authorization\\MembershipPermissionReader',
 'Platform\\Contracts\\LifecycleSchoolDirectory':'SchoolOrg\\Infrastructure\\Erasure\\SchoolLifecycleDirectory',
 'AiCore\\Contracts\\HomeworkIntegrityScan':'Journal\\Infrastructure\\Ai\\HomeworkIntegrityScanAdapter',
 'AiCore\\Contracts\\DictatedBehaviorNotePort':'Journal\\Infrastructure\\Dictation\\DictatedBehaviorNoteWriter',
 'Contingent\\Contracts\\StudentEducationLifecycle':'Contingent\\Infrastructure\\StudentEducationLifecycleReader',
 'SchoolOrg\\Contracts\\ScheduleRecalculator':'Timetable\\Application\\Materialization\\RecalculateSchedule',
 'Journal\\Contracts\\ParentVisibility':'Journal\\Application\\Marks\\ParentVisibilityPolicy',
}
# Exact local binding implementations from provider syntax; retained graph reference, not runtime authority.
for module in owned:
 text=(ROOT/f'Modules/{module}/src/{module}ServiceProvider.php').read_text()
 imports={}
 for fqn,alias in re.findall(r'^use ([\w\\]+)(?: as (\w+))?;',text,re.M):imports[alias or fqn.split('\\')[-1]]=fqn
 def qualify(n):
  head,sep,tail=n.partition('\\')
  return (imports[head]+sep+tail) if head in imports else module+'\\'+n
 for abstract,concrete in re.findall(r'(?:bind|scoped)\((?:abstract: )?([\w\\]+)::class, (?:concrete: )?([\w\\]+)::class',text):
  local[qualify(abstract)]=qualify(concrete)
remote_prefix={'Identity','Files','Government','AiCore','Moderation','Billing','Showcase','Notifications','Clubs','Messenger','Marketplace','Learning','ContentStudio'}
remote_exact={'Platform\\Contracts\\EventBus','Platform\\Contracts\\EventRegistry','Platform\\Contracts\\AuditPort','Platform\\Contracts\\SettingsPort','Platform\\Contracts\\DataLifecycleRegistry','Platform\\Contracts\\StateMachinePort','Platform\\Infrastructure\\Lifecycle\\TombstoneRetentionRunner'}
def remote(name):return (name.split('\\')[0] in remote_prefix or name in remote_exact) and name not in local and name not in {'Identity\\Contracts\\SchoolMembershipData','Files\\Contracts\\FileVisibility'}
methods={c+'::'+n:(c,n,m) for c,r in src.items() for n,m in r['methods'].items() if n!='__construct' and 'ServiceProvider' not in c}
direct={};links={}
for key,(c,n,m)in methods.items():
 r=src[c];deps={d for d in m['dependencies'] if remote(d)};calls=set()
 for call in m['calls']:
  if 'self'in call:callee=c+'::'+call['self']
  else:
   typ=call.get('class') or r['properties'].get(call.get('property'))
   if not typ:continue
   typ=local.get(typ,typ);callee=typ+'::'+call['method']
   if remote(typ):deps.add(typ)
  if callee in methods:calls.add(callee)
 direct[key]=deps;links[key]=calls
hazards={k:set(v)for k,v in direct.items()}
while True:
 changed=False
 for k,v in hazards.items():
  before=len(v)
  for callee in links[k]:v.update(hazards[callee])
  changed |= len(v)!=before
 if not changed:break
ledger=[]
for key,dependencies in hazards.items():
 if not dependencies:continue
 c,n,m=methods[key]
 if n.startswith('__') or not m['public']:continue
 # Explicitly no readiness gate for metadata declarations.
 if n in {'model','mechanism','settingKey','guards','transitions','creation','transition','assignment','fastTrackCreation','topologies'}:continue
 mod=c.split('\\')[0];name=re.sub(r'(?<!^)(?=[A-Z])','_',c.split('\\')[-1]).lower()
 operation='school.'+mod.lower()+'.'+name+'.'+re.sub(r'(?<!^)(?=[A-Z])','_',n).lower()
 ledger.append({'class':c,'path':src[c]['path'],'method':n,'operation':operation,'dependencies':sorted(dependencies),'direct_dependencies':sorted(direct[key]),'calls':sorted(links[key])})
(OUT/'operation-plan.json').write_text(json.dumps({'state':'proposed_exact_before_edits','operations':ledger,'local_bindings':local},ensure_ascii=False,indent=2)+'\n')
print(json.dumps({'operations':len(ledger),'classes':len({e['class']for e in ledger})}))

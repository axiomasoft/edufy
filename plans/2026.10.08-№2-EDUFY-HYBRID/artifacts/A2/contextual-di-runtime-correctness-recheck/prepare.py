from pathlib import Path
import hashlib,json,shutil,subprocess
R=Path('/home/vostrikov/projects/edufy'); O=Path(__file__).resolve().parent; P=O.parents[2]; A=O.parent/'contextual-di-runtime-correctness-fix'; S=R/'storage/hybrid/contextual-di-runtime-correctness-recheck'; F=S/'fixture'; AF=R/'storage/hybrid/contextual-di-runtime-correctness-fix/fixture'
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
checks=[]
def check(ok,label):
 assert ok,label
 checks.append(label)
check(Path.cwd()==R,'cwd');check(subprocess.check_output(['git','rev-parse','--show-toplevel'],text=True).strip()==str(R),'gitroot')
(O/'initial-git-status.txt').write_text(subprocess.check_output(['git','status','--short'],text=True))
for p,h in {P/'execution/A2-contextual-di-runtime-correctness-fix.md':'2a35d8f2de66fa088b3a565f3a356a99e899a4dfeae1bef67d47edafc4baccfe',A/'terminal-result.json':'e2eab8ba9b6d4504e0d6c3da85650875f231b467a67744b4edaa1c37f889189d',P/'execution/A2-contextual-di-runtime-implementation-review.md':'ec09aadb3d53b231e2120bac464bbc1eb202fac55197897250dc2a527ecedb28',O.parent/'contextual-di-runtime-implementation-review/terminal-result.json':'d3464ab2a9c02fbc632447e4654c501e7ba15eea96213a7f59de9d57e2df42d6',R/'scripts/hybrid/artifacts.py':'50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431'}.items():check(sha(p)==h,'pinned '+str(p.relative_to(R)))
lease=json.loads((P/'execution/A2-contextual-di-runtime-correctness-source-lease.json').read_text());terminal=json.loads((A/'terminal-result.json').read_text())
source={}
for p,row in terminal['source_paths'].items():
 check(sha(R/p)==row['new_sha256'],'patched '+p);check(sha(A/'original'/p)==lease['paths'][p],'original '+p);check(sha(AF/p)==sha(R/p),'actual frozen '+p);source[p]=sha(R/p)
for p in (R/'app/Runtime').rglob('*.php'):
 check(sha(AF/p.relative_to(R))==sha(p),'actual runtime '+str(p.relative_to(R)));source[str(p.relative_to(R))]=sha(p)
check(sha(AF/'bootstrap/runtime.php')==sha(R/'bootstrap/runtime.php'),'actual bootstrap');source['bootstrap/runtime.php']=sha(R/'bootstrap/runtime.php')
oldterminal=json.loads((O.parent/'contextual-di-runtime-implementation/terminal-result.json').read_text())
for p,row in oldterminal['source_paths'].items():
 if p not in lease['paths']:check(sha(R/p)==row['new_sha256'],'unleased unchanged '+p)
final=json.loads((A/'final-readonly-loader-map.stdout').read_text());old=json.loads((O.parent/'contextual-di-runtime-implementation/final-readonly.stdout').read_text())
check(final['php']=='8.5.8' and len(final['cases'])==116 and set(final['cases'].values())=={'PASS'},'author116 actual stdout');check(len(old['cases'])==76 and set(old['cases'])<=set(final['cases']),'original76 retained')
author_receipts=[]
for p in sorted(A.glob('*-receipt.json')):
 v=json.loads(p.read_text());name=p.name.removesuffix('-receipt.json');cl=json.loads((A/(name+'-cleanup.json')).read_text()); cmds=v['commands']
 check(v['pre_start_validated'] and v['helper_sha256']==sha(R/'scripts/hybrid/artifacts.py'),'author helper/isolation '+name)
 check(cl['absent'] and cl['compose_down_exit']==0 and cl['container']==v['container'],'author cleanup '+name)
 create=next(i for i,x in enumerate(cmds) if 'create' in x['argv']);start=next(i for i,x in enumerate(cmds) if x['argv'][:2]==['docker','start']);inspect=next(i for i,x in enumerate(cmds) if x['argv'][:2]==['docker','inspect'] and x['exit']==0)
 check(any('config' in x['argv'] and '--format' in x['argv'] for x in cmds[:create]) and create<inspect<start,'author ordering '+name)
 # Query only the recorded exact ID and exact compose project, never the Docker inventory.
 for cmd in [ ['docker','inspect',v['container']],next(x['argv'] for x in reversed(cmds) if 'ps' in x['argv'] and '-q' in x['argv']) ]:
  result=subprocess.run(cmd,text=True,capture_output=True);author_receipts.append({'argv':cmd,'exit':result.returncode,'stdout':result.stdout,'stderr':result.stderr})
  check((result.returncode==1 and v['container'] in result.stderr) if cmd[1]=='inspect' else (result.returncode==0 and not result.stdout.strip()),'current exact author absence '+name+' '+cmd[1])
check(len(list(A.glob('*-receipt.json')))==7,'author7 invocations')
if F.exists(): shutil.rmtree(F)
shutil.copytree(AF,F,symlinks=False)
oldbase='/app/storage/hybrid/contextual-di-runtime-correctness-fix/fixture';newbase='/app/storage/hybrid/contextual-di-runtime-correctness-recheck/fixture'
extra=['Modules/Notifications/src/Domain/Models/Notification.php','packages/kernel/src/Platform/Domain/Models/BelongsToSchool.php','packages/kernel/src/Platform/Infrastructure/Tenancy/BelongsToSchoolScope.php']
for path in extra:
 dest=F/path;dest.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(R/path,dest);source[path]=sha(R/path)
cm=F/'vendor/composer/autoload_classmap.php';text=cm.read_text().replace(oldbase,newbase)
for tail in ['Domain/Models/BelongsToSchool.php','Infrastructure/Tenancy/BelongsToSchoolScope.php']:
 text=text.replace('/Modules/Platform/src/'+tail,'/packages/kernel/src/Platform/'+tail)
cm.write_text(text)
# Test-owned classmap and authority only: real patched runtime and model files stay byte-identical.
audit=json.loads((F/'runtime/di-admission.json').read_text());audit['files']['vendor/composer/autoload_classmap.php']=sha(cm)
for path in extra: audit['files'][path]=sha(F/path)
model='Modules/Notifications/src/Domain/Models/Notification.php'
for ordinal,identity in enumerate(['Platform\\Contracts\\PersonalData','Illuminate\\Database\\Eloquent\\Attributes\\Table']):
 audit['attributes'].append({'path':model,'sha256':sha(F/model),'symbol':'Notifications\\Domain\\Models\\Notification','scope':'class','parameter':None,'ordinal':ordinal,'identity':identity,'attribute_span':[0,1]})
(F/'runtime/di-admission.json').write_text(json.dumps(audit))
receipt=json.loads((F/'receipt.json').read_text())
for k in ['base_path','storage_root','cache_root']:receipt[k]=receipt[k].replace(oldbase,newbase)
for path in extra: receipt['artifact']['files'][path]=sha(F/path)
receipt['artifact']['files']['vendor/composer/autoload_classmap.php']=sha(cm);receipt['artifact']['files']['runtime/di-admission.json']=sha(F/'runtime/di-admission.json')
receipt['composition']['profiles']['notifications']['processes']['http']['di_admission']['audit']['sha256']=sha(F/'runtime/di-admission.json')
(F/'receipt.json').write_text(json.dumps(receipt))
for p,h in source.items():check(sha(F/p)==h,'review fixture actual '+p)
check(sha(F/model)==sha(R/model),'actual Notification model')
inventory={p.relative_to(S).as_posix():sha(p) for p in F.rglob('*') if p.is_file()}
(O/'prepared-inputs.json').write_text(json.dumps({'checks':checks,'source_hashes':source,'immutable_fixture_inventory':inventory,'fixture_only':True,'model_source':{model:sha(R/model)},'author_current_absence_commands':author_receipts},indent=2)+'\n')
print(json.dumps({'preparation_checks':len(checks),'immutable_files':len(inventory),'actual_runtime':source['app/Runtime/RuntimeApplication.php']}))

from pathlib import Path
import hashlib,json,re,subprocess
root=Path(__file__).resolve().parents[5]
assert root==Path('/home/vostrikov/projects/edufy')
out=Path(__file__).resolve().parent
source=out.parent/'academy-detail'
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
checks=[]
inv=json.loads((source/'source-inventory.json').read_text())
files=sorted((root/'Modules/Clubs').rglob('*.php'))
actual={str(p.relative_to(root)):sha(p) for p in files}
recorded={x['path']:x['sha256'] for x in inv['files']}
checks.append({'id':'exact-current-Clubs-inventory','pass':actual==recorded,'counts':{p:sum('/'+p+'/' in '/'+str(x.relative_to(root)) for x in files) for p in ['src','database','tests']},'total':len(files)})
for name,input,key in [('registrations','architecture/manifests/registrations.json','registrations'),('code','architecture/ledger/code-links.json','links'),('data','architecture/ledger/data-links.json','links')]:
 data=json.loads((root/input).read_text())[key]
 selected=[r for r in data if r.get('consumer_module')=='Clubs' or r.get('source',{}).get('path','').startswith('Modules/Clubs/')]
 saved=json.loads((source/('a1-'+name+'.json')).read_text())
 checks.append({'id':'A1-'+name,'pass':saved['records']==selected and saved['count']==len(selected) and saved['input_sha256']==sha(root/input),'count':len(selected),'input_sha256':sha(root/input)})
gap=json.loads((source/'declaration-gap.json').read_text())
checks.append({'id':'six-declaration-bytes','pass':all(r['sha256']==sha(root/r['path']) and r['source']==(root/r['path']).read_text() for r in gap['files']),'count':len(gap['files'])})
receipt=json.loads((source/'topology-target-receipt.json').read_text())
checks.append({'id':'topology-runner-integrity','pass':receipt['runner_sha256']==sha(source/'topology-probe.php')})
topology=json.loads((source/'topology-target.stdout').read_text())
checks.append({'id':'topology-receipt-limits','pass':len(topology['transitions'])==18 and len(topology['creations'])==3 and topology['business_callback_instances']==63 and topology['callbacks_executed']==0 and not topology['provider_invoked'],'ordinary':18,'creations':3,'callback_instances':63,'callbacks_executed':0})
paths=files+[root/p for p in ['app/Runtime/CompositionManifest.php','app/Runtime/RuntimeApplication.php','app/Runtime/RuntimeConsoleKernel.php','app/Runtime/RuntimeConsoleApplication.php','packages/kernel/src/KernelServiceProvider.php','packages/kernel/src/StateMachine/StateMachineRegistrar.php','packages/kernel/src/Attachments/AttachmentRegistrar.php','packages/kernel/src/Lifecycle/LifecycleRegistrar.php','vendor/laravel/framework/src/Illuminate/Container/Container.php','scripts/hybrid/artifacts.py','architecture/composition/academy.json']]+[root/r['path'] for r in gap['files']]
registry_sources=list((root/'packages/kernel/src').rglob('*.php'))+list((root/'app/Runtime').rglob('*.php'))
checks.append({'id':'common-event-consumer-API-current-absence','pass':not any('LocalEventConsumerRegistrar' in p.read_text() for p in registry_sources),'meaning':'dependency remains held, not an executable owner API'})
result={'status':'PASS_source_receipt_consistency_only','git_head':subprocess.check_output(['git','rev-parse','HEAD'],cwd=root,text=True).strip(),'checks':checks,'files':{str(p.relative_to(root)):sha(p) for p in sorted(set(paths))},'limitations':['No projected Composer tree','No provider invocation','No callback execution','No DB business tests','No source closure or final A2 acceptance']}
assert all(c['pass'] for c in checks)
(out/'source-checks.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n')
print(json.dumps({'checks':len(checks),'Clubs_PHP':len(files),'result':result['status']},ensure_ascii=False))

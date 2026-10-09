from pathlib import Path
import hashlib,json,subprocess
R=Path('/home/vostrikov/projects/edufy');O=Path(__file__).resolve().parent;P=O.parents[2]
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
lease=json.loads((P/'execution/A2-contextual-di-runtime-correctness-source-lease.json').read_text())
prepared=json.loads((O/'prepared-inputs.json').read_text());source={}
for path,old in lease['paths'].items():
 assert sha(O/'original'/path)==old
 assert sha(R/path)==prepared['source_hashes'][path]
 source[path]={'old_sha256':old,'new_sha256':sha(R/path)}
original=json.loads((O.parent/'contextual-di-runtime-implementation/terminal-result.json').read_text())
for path,row in original['source_paths'].items():
 if path not in lease['paths']:assert sha(R/path)==row['new_sha256'],path
assert sha(P/'execution/A2-contextual-di-runtime-implementation-review.md')==lease['review_report_sha256']
assert sha(O.parent/'contextual-di-runtime-implementation-review/terminal-result.json')==lease['review_terminal_sha256']
assert sha(O.parent/'contextual-di-runtime-implementation/terminal-result.json')=='5bf845cb0a562857596704b0ba0d132fa48c8cd18570670d678716218b480496'
final=json.loads((O/'final-readonly-loader-map.stdout').read_text())
prior=json.loads((O.parent/'contextual-di-runtime-implementation/final-readonly.stdout').read_text())
assert final['case_count']==116 and len(final['cases'])==116 and set(final['cases'].values())=={'PASS'} and final['php']=='8.5.8'
assert set(prior['cases'])<=set(final['cases']) and len(prior['cases'])==76
immutable=json.loads((O/'final-readonly-loader-map-immutable-after.json').read_text());assert immutable['files_unchanged'] and immutable['file_count']==16412
commands=[];cleanups=[]
for receipt in sorted(O.glob('*-receipt.json')):
 row=json.loads(receipt.read_text());name=receipt.name.removesuffix('-receipt.json')
 assert row['helper_sha256']=='50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431' and row['pre_start_validated']
 cleanup=json.loads((O/(name+'-cleanup.json')).read_text());assert cleanup['absent'] and cleanup['compose_down_exit']==0 and cleanup['container']==row['container']
 recorded=row['commands'];assert any(r['argv'][:2]==['docker','inspect'] and r['argv'][-1]==row['container'] and r['exit']==1 for r in recorded)
 assert any(r['argv'][-5:]==['ps','-a','-q','tooling'] or ('ps' in r['argv'] and '-q' in r['argv'] and r['exit']==0 and r['stdout']=='') for r in recorded)
 commands.append({'command':'python3 '+receipt.with_name('run.py').relative_to(R).as_posix()+' '+name+(' --reuse-fixture' if name.startswith('final-readonly') else ''),'driver_exit':0 if row['exit']==0 else 1,'target_exit':row['exit'],'receipt':receipt.name})
 cleanups.append({'container':row['container'],'cleanup':name+'-cleanup.json','absent':True,'down_exit':0})
args=['git','diff','--check','--',*lease['paths']];result=subprocess.run(args,cwd=R,text=True,capture_output=True);assert result.returncode==0
(O/'diff-check.json').write_text(json.dumps({'argv':args,'exit':result.returncode,'stdout':result.stdout,'stderr':result.stderr},indent=2)+'\n')
head=subprocess.run(['git','rev-parse','HEAD'],cwd=R,text=True,capture_output=True,check=True).stdout.strip()
terminal={'status':'READY_FOR_FRESH_INDEPENDENT_RUNTIME_RECHECK','acceptance_granted':False,'source_paths':source,'helper_sha256':sha(R/'scripts/hybrid/artifacts.py'),'original76_retained':True,'final_case_count':116,'final_target_exit':0,'php':'8.5.8','immutable':immutable,'commands':commands,'cleanup':cleanups,'diff_check_exit':0,'head_at_audit':head,'original_Files97_evidence_retained_not_rerun':True,'remaining':['limited source-owner guard/witness refresh','fresh independent runtime repair recheck','source implementation review','root build-projection integration','all15 source states','LA1/LA2','112 cold/cached boots','Notifications followups','whole A2']}
(O/'terminal-result.json').write_text(json.dumps(terminal,indent=2)+'\n')
print(json.dumps({'source_paths':len(source),'checks':116,'cleanup_invocations':len(cleanups),'original76_retained':True,'status':terminal['status']}))

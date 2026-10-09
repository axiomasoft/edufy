from pathlib import Path
import ast,hashlib,json,subprocess
R=Path('/home/vostrikov/projects/edufy');O=Path(__file__).resolve().parent;P=O.parents[2];S=R/'storage/hybrid/contextual-di-runtime-correctness-recheck';F=S/'fixture';A=O.parent/'contextual-di-runtime-correctness-fix';sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest();checks=[]
def check(ok,label):
 assert ok,label
 checks.append(label)
def constants(path,names):
 result={}
 for node in ast.parse(path.read_text()).body:
  if isinstance(node,ast.Assign):
   for target in node.targets:
    if isinstance(target,ast.Name) and target.id in names:result[target.id]=ast.literal_eval(node.value)
 return result
prepared=json.loads((O/'prepared-inputs.json').read_text())
for p,h in prepared['source_hashes'].items():check(sha(R/p)==h and sha(F/p)==h,'actualsource unchanged '+p)
for p,h in json.loads((A/'hashes.json').read_text()).items():check(sha(R/p)==h,'author evidence '+p)
index=json.loads((P/'artifacts/A2/sixth-batch/runtime-pre-correction-source/index.json').read_text());check(len(index['files'])==11 and not index['accepted'],'original11 preserved failed verdict')
for p,row in index['files'].items():check(sha(R/row['snapshot'])==row['sha256'],'original11 capsule '+p)
inputs=json.loads((P/'artifacts/A2/contextual-di-admission-detail/inputs.json').read_text())
for p,h in inputs['source_inputs'].items():
 if '/notifications-detail-recheck/' in p:check(sha(R/p)==h,'originalnine evidence '+p)
recipes=json.loads((F/'architecture/composition/runtime-di-bindings.json').read_text())['recipes'];base={x['id']:x for x in recipes if x['id'].startswith('di.base.recipe.')}
sourceconstants=constants(R/'scripts/hybrid/source-di.py',{'TECHNICAL_RECIPES','FIELD_METADATA','FIELD_METADATA_SOURCE_HASHES','_GUARD_SOURCE_HASHES'})
check(len(base)==18 and set(base)==set(sourceconstants['TECHNICAL_RECIPES']),'exact18 technical recipe IDs')
for id,expected in sourceconstants['TECHNICAL_RECIPES'].items():
 for k,v in expected.items():check((sorted(base[id][k])==sorted(v)) if k=='roles' else base[id][k]==v,'finite18 source-consumer '+id+' '+k)
check({x['id']:x['replaces'] for x in base.values() if x['replaces']}=={'di.base.recipe.15':'di.base.recipe.02','di.base.recipe.16':'di.base.recipe.07'},'two unresolved declared replacements')
metadata=json.loads((O/'source-witness.stdout').read_text())['metadata'];check(sourceconstants['FIELD_METADATA']=={k:v[0] for k,v in metadata.items()},'exact metadata path compiler/runtime alignment');check(sourceconstants['FIELD_METADATA_SOURCE_HASHES']=={k:v[1] for k,v in metadata.items()},'exact metadata hash compiler/runtime alignment')
for k,v in metadata.items():check(sha(R/v[0])==v[1],'actual metadata declaration '+k)
refreshlease=json.loads((P/'execution/A2-contextual-di-source-witness-refresh-lease.json').read_text())
check(set(refreshlease['paths'])=={'architecture/composition/runtime-di-bindings.json','scripts/hybrid/source-di.py'} and not refreshlease['acceptance_granted'],'concurrent exacttwo source refresh lease unaccepted')
for path,h in refreshlease['runtime_source_hashes'].items():check(prepared['source_hashes'][path]==h and sourceconstants['_GUARD_SOURCE_HASHES'][path]==h,'concurrent refreshed stable runtime pin '+path)
refresh_evidence={
 'architecture/composition/runtime-di-bindings.json':'59068236f9724b805385c43d18de40269652ce4cffdffd0adfb222906906fe13',
 'scripts/hybrid/source-di.py':'ce79973ca9788047121e27b210ebeb80a2fd914eb14ec65e2a2b2726edefb1ac',
 str(P.relative_to(R)/'execution/A2-contextual-di-source-witness-refresh.md'):'bba98865298043110ea0a9ce4a56e03ab29d4ccd1d65754aaa8e0d3237a0ab91',
 str(P.relative_to(R)/'artifacts/A2/contextual-di-source-witness-refresh/terminal-result.json'):'67e4412751a11bc0425a288b3a56cc3b257c84b29962b32d4ef917800ffbe2a1'}
for path,h in refresh_evidence.items():check(sha(R/path)==h,'unaccepted concurrent refresh current evidence '+path)
oldsource=P/'artifacts/A2/sixth-batch/source-pre-runtime-refresh/scripts/hybrid/source-di.py.snapshot'
check(sha(oldsource)==refreshlease['paths']['scripts/hybrid/source-di.py'],'original PRE_REPAIR source snapshot')
check(constants(oldsource,{'_GUARD_SOURCE_HASHES'})['_GUARD_SOURCE_HASHES']['app/Runtime/RuntimeApplication.php']=='f5397c410adc11cd5dd55bb53b286fce5d7bd2e2f7aa918b0f0ea316f18e1bd1','historical PRE_REPAIR pin preserved')
function=json.loads((O/'independent-functional.stdout').read_text());check(function['php']=='8.5.8' and function['count']==74 and set(x['result'] for x in function['observations'].values())=={'PASS'},'independent74 actual functional observations')
replay=json.loads((O/'author-replay.stdout').read_text());old=json.loads((O.parent/'contextual-di-runtime-implementation/final-readonly.stdout').read_text());check(replay['php']=='8.5.8' and replay['case_count']==116 and set(replay['cases'].values())=={'PASS'} and len(old['cases'])==76 and set(old['cases'])<=set(replay['cases']),'author116 actual independent replay retains76')
witness=json.loads((O/'source-witness.stdout').read_text());check(witness['php']=='8.5.8' and witness['count']==122,'independent actual AST18/bridge/metadata122')
invocations=[];cleanup_checks=[]
for name in ['independent-first','independent','independent-functional','author-replay','source-witness']:
 commands=json.loads((O/(name+'-commands.json')).read_text());cl=json.loads((O/(name+'-cleanup.json')).read_text());check(cl['absent'] and cl['compose_down_exit']==0,'cleanup recorded '+name)
 create=next(i for i,x in enumerate(commands) if 'create' in x['argv']);check(any('config' in x['argv'] and '--format' in x['argv'] for x in commands[:create]),'rendered beforecreate '+name)
 started=any(x['argv'][:2]==['docker','start'] for x in commands)
 if name in ['independent-first','independent']:check(not started,'reviewer setup failed beforestart '+name);target_exit=None;driver_exit=1
 else:
  receipt=json.loads((O/(name+'-receipt.json')).read_text());check(receipt['target_exit']==0 and receipt['pre_start_validated'] and receipt['container']==cl['container'],'actual result '+name)
  actual=json.loads((O/(name+'-before-inspect.json')).read_text())[0];check(actual['HostConfig']['ReadonlyRootfs'] and actual['HostConfig']['NetworkMode']=='none' and not actual['HostConfig']['PortBindings'],'readonly networknone noports '+name)
  check(any(v['Source']==str(F) and not v['RW'] for v in actual['Mounts']),'fixture readonly '+name)
  check(json.loads((O/(name+'-immutable-after.json')).read_text())['files_unchanged'],'all frozen unchanged '+name);target_exit=0;driver_exit=0
 for command in [['docker','inspect',cl['container']],next(x['argv'] for x in reversed(commands) if 'ps' in x['argv'] and '-q' in x['argv'])]:
  result=subprocess.run(command,text=True,capture_output=True);cleanup_checks.append({'argv':command,'exit':result.returncode,'stdout':result.stdout,'stderr':result.stderr});check((result.returncode==1 and cl['container'] in result.stderr) if command[1]=='inspect' else result.returncode==0 and not result.stdout.strip(),'current exact absence '+name+' '+command[1])
 invocations.append({'name':name,'driver_exit':driver_exit,'target_exit':target_exit,'container':cl['container'],'absent':True,'compose_down_exit':0,'receipt':name+'-receipt.json' if started else None,'commands':name+'-commands.json'})
(O/'current-cleanup.json').write_text(json.dumps(cleanup_checks,indent=2)+'\n')
argv=['git','diff','--check','--','app/Runtime/RuntimeApplication.php','app/Runtime/BindingAdmission.php','app/Runtime/SourceDIAdmission.php','tests/Unit/Runtime/BindingAdmissionTest.php','tests/Unit/Runtime/ContextualAdmissionTest.php',str(P.relative_to(R)/'execution/A2-contextual-di-runtime-correctness-recheck.md')];diff=subprocess.run(argv,text=True,capture_output=True);check(diff.returncode==0,'scoped git diffcheck');(O/'diff-check.json').write_text(json.dumps({'argv':argv,'exit':diff.returncode,'stdout':diff.stdout,'stderr':diff.stderr},indent=2)+'\n')
(O/'audit-result.json').write_text(json.dumps({'checks':checks,'count':len(checks),'finite18':True,'metadata_alignment':True,'original11_preserved':True,'originalnine_preserved':True,'source_pins':'AUTHORIZED_TWO_PATH_REFRESH_UNACCEPTED','fixture_only':True},indent=2)+'\n')
report=P/'execution/A2-contextual-di-runtime-correctness-recheck.md'
terminal={'status':'INDEPENDENT_RUNTIME_CORRECTNESS_RECHECK_PASS_BOUNDED','original_findings':{'RDI-I1':'CLOSED_BOUNDED','RDI-I2':'CLOSED_BOUNDED','RDI-I3':'CLOSED_BOUNDED','strict_binding_row_shape':'CLOSED_BOUNDED'},'new_concrete_issues':[],'actual_functional_checks':74,'source_witness_checks':122,'author_replay_checks':116,'original76_retained':True,'original11_preserved':True,'originalnine_evidence_preserved':True,'immutable_file_count':len(prepared['immutable_fixture_inventory']),'php':'8.5.8','helper_sha256':sha(R/'scripts/hybrid/artifacts.py'),'source_paths':prepared['source_hashes'],'author_report_sha256':sha(P/'execution/A2-contextual-di-runtime-correctness-fix.md'),'author_terminal_sha256':sha(A/'terminal-result.json'),'report_sha256':sha(report) if report.exists() else None,'invocations':invocations,'reviewer_preparation_failure':{'command':'python3 '+str(O.relative_to(R)/'prepare.py'),'exit':1,'target_started':False,'reason':'author fixture omitted real Notification model; own prepare subsequently copies actual model plus two kernel declarations'},'audit_checks':len(checks),'source_witness_refresh':'AUTHORIZED_TWO_PATH_REFRESH_COMPLETED_AUTHOR_PENDING_SOURCE_REVIEW', 'source_refresh_lease_sha256':sha(P/'execution/A2-contextual-di-source-witness-refresh-lease.json'), 'unaccepted_source_refresh_evidence':refresh_evidence,'acceptance_scope':'only exact patched runtime correctness repair and finite mechanism regression evidence','whole_source_accepted':False,'native_or_boot_accepted':False,'all15_source_pending':True,'LA1_LA2_pending':True,'all112_boots_pending':True,'whole_A2_pending':True,'next_step':'root verify this independent terminal and the separately authorized exacttwo source refresh, then complete independent source review before one-shot projection/replay integration'}
(O/'terminal-result.json').write_text(json.dumps(terminal,indent=2)+'\n');hashes={str(p.relative_to(R)):sha(p) for p in O.rglob('*') if p.is_file() and p.name!='hashes.json'}
if report.exists():hashes[str(report.relative_to(R))]=sha(report)
(O/'hashes.json').write_text(json.dumps(hashes,indent=2)+'\n')
print(json.dumps({'status':terminal['status'],'audit_checks':len(checks),'containers_cleaned':len(invocations),'source_unchanged':True,'functional':74,'AST_source_witness':122,'author116':116}))

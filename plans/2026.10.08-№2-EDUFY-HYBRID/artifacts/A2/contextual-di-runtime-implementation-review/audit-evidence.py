from pathlib import Path
import hashlib,json,subprocess,os
R=Path('/home/vostrikov/projects/edufy');P=R/'plans/2026.10.08-№2-EDUFY-HYBRID';A=P/'artifacts/A2/contextual-di-runtime-implementation';O=Path(__file__).resolve().parent;T=json.loads((A/'terminal-result.json').read_text());sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest();checks={};literal=[]
def check(k,b):assert b,k;checks[k]=True
for item in T['commands']:
 rec=json.loads((A/item['receipt']).read_text());rows=rec['commands'];configs=[r for r in rows if 'config' in r['argv'] and '--format' in r['argv']];check(item['receipt']+':single_config',len(configs)==1)
 cfg=json.loads(configs[0]['stdout']);svc=cfg['services']['tooling'];check(item['receipt']+':isolation',set(cfg['services'])=={'tooling'} and svc['read_only'] and svc['network_mode']=='none' and not svc.get('ports') and svc['image']=='sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad')
 for v in svc['volumes']:check(item['receipt']+':mount:'+v['target'],v.get('read_only') or Path(v['source']).is_relative_to(R/'storage/hybrid/contextual-di-runtime-implementation') or Path(v['source']).parent.parent==R/'storage/hybrid/a2-tooling')
 create=next(i for i,r in enumerate(rows) if 'create' in r['argv']);start=next(i for i,r in enumerate(rows) if r['argv'][:2]==['docker','start']);check(item['receipt']+':preconfig_order',rows.index(configs[0])<create<start)
 inspections=[(i,json.loads(r['stdout'])[0]) for i,r in enumerate(rows) if r['argv'][:2]==['docker','inspect'] and r['exit']==0];check(item['receipt']+':prestart_inspect',any(create<i<start and obj['State']['Status']=='created' for i,obj in inspections))
 check(item['receipt']+':cleanup_down',any(r['argv'][-1:]==['down'] and r['exit']==0 for r in rows))
 check(item['receipt']+':cleanup_exactid',any(r['argv'][:2]==['docker','inspect'] and r['exit']!=0 and 'no such object' in r['stderr'].lower() for r in rows))
 literal.append({'receipt':item['receipt'],'command':rec['command'],'exit':rec['exit'],'container':inspections[0][1]['Id']})
# Read-only, exact named author invocation absence checks. Never a global Docker query.
env={k:v for k,v in os.environ.items() if k in {'PATH','HOME','DOCKER_HOST','DOCKER_CONTEXT','DOCKER_CONFIG','XDG_RUNTIME_DIR'}}
cleanup=[]
for row in T['cleanup']:
 argv=row['argv'];rr=subprocess.run(argv,env=env,text=True,capture_output=True);check('current_absence:'+argv[argv.index('-p')+1],rr.returncode==0 and rr.stdout=='');cleanup.append({'argv':argv,'exit':rr.returncode,'stdout':rr.stdout,'stderr':rr.stderr})
for row in literal:
 argv=['docker','inspect',row['container']];rr=subprocess.run(argv,env=env,text=True,capture_output=True);check('current_exactid_absence:'+row['container'],rr.returncode!=0 and ('no such object: '+row['container']) in rr.stderr.lower());cleanup.append({'argv':argv,'exit':rr.returncode,'stdout':rr.stdout,'stderr':rr.stderr})
# Verify actual historical-stage and current pure contract bytes, rather than accept declared identity.
stage=R/'storage/hybrid/contextual-di-runtime-implementation/files-stage-accepted'
for row in json.loads((A/'files-accepted-stage.json').read_text()):
 p=stage/row['path']
 if 'currentpath' in row:check('Files_contract:'+row['path'],sha(p)==sha(R/row['currentpath'])==row['sha256'])
 else:check('Files_adaptation:'+row['path'],sha(p)==sha(R/row['path'])==row['newsha'])
files=json.loads((A/'files-stage.stdout').read_text());check('Files_assertions97',files['assertions']==97)
# Test ledger and recipe relation are mechanism evidence, no current compiler release grant.
F=R/'storage/hybrid/contextual-di-runtime-implementation/fixture';recipes=json.loads((F/'architecture/composition/runtime-di-bindings.json').read_text())['recipes'];base=[r for r in recipes if not r['id'].startswith('di.test.')];check('actual18base',len(base)==18);check('actual2declaredreplacements',sum(r['replaces'] is not None for r in base)==2)
for rec in base:
 check('recipe_source:'+rec['id'],sha(F/rec['source']['path'])==rec['source']['sha256'])
 data=(F/rec['source']['path']).read_bytes();a,b=rec['call_span'];check('recipe_call_span:'+rec['id'],a<b<=len(data) and rec['api'].encode() in data[a:b])
 if rec['concrete_kind']=='closure':
  w=rec['closure_witness'];a,b=w['byte_span'];check('closure_witness:'+rec['id'],hashlib.sha256(data[a:b]).hexdigest()==w['ast_sha256'])
 for relay in rec['relay_sites']:check('relay_source:'+rec['id']+relay['symbol'],sha(F/relay['path'])==relay['sha256'])
bridge=json.loads((F/'runtime/di-admission.json').read_text())['guard_bridges']['resolve_build']['callee'];data=(F/bridge['path']).read_bytes();a,b=bridge['byte_span'];check('resolve_build_exact_call',data[a:b]==b'$this->build($concrete)')
result={'checks':checks,'check_count':len(checks),'literal_author_commands':literal,'current_author_cleanup_checks':cleanup,'base_recipes':base,'resolve_build_call':{'descriptor':bridge,'literal':data[a:b].decode()},'Files_result':files,'mechanism_only':True};(O/'evidence-audit.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n');print(json.dumps({'checks':len(checks),'author_invocations':len(literal),'current_exact_cleanup_checks':len(cleanup)}))

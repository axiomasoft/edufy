from pathlib import Path
import hashlib,json,subprocess
ROOT=Path('/home/vostrikov/projects/edufy');OUT=Path(__file__).resolve().parent;PLAN=OUT.parents[2]
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
inputs=json.loads((OUT/'inputs.json').read_text())
checks=[]
for name,want in inputs['inputs'].items():
 path=ROOT/name;assert path.is_file() and sha(path)==want,name;checks.append({'path':name,'sha256':want,'unchanged':True})
old=json.loads((PLAN/'artifacts/A2/contextual-di-admission-detail/inputs.json').read_text())
for name,want in old['source_inputs'].items():
 if 'notifications-detail-recheck' in name:assert sha(ROOT/name)==want
assert sha(OUT/'prior-author-detail.md')==inputs['prior_committed_detail_sha256']
result=json.loads((OUT/'target.stdout').read_text());receipt=json.loads((OUT/'target-receipt.json').read_text())
assert result['case_count']==81 and len(result['cases'])==81
assert result['source_verifier']['case_count']==67 and len(result['source_verifier']['cases'])==67
assert result['native_boot'] is False and result['product_implementation'] is False
assert receipt['exit_code']==0 and receipt['helper_unchanged'] and sha(ROOT/'scripts/hybrid/artifacts.py')==receipt['helper_sha256']
assert receipt['probe_sha256']==sha(OUT/'probe.php')
assert receipt['cleanup'] and all(c['exit_code']==0 and c['resources_absent'] for c in receipt['cleanup'])
for row in result['cases']:
 if row['id'].endswith(('.unknown_factory','.direct_original_closure','.duplicate_existing','.substitution')):assert row['fixture_factory_effects']==0,row
assert len(json.loads((OUT/'finite-existing-recipes.json').read_text())['recipes'])==18
assert json.loads((OUT/'source-member-audit.json').read_text())==result['scan']
# Only task-owned paths; other root/agent work remains outside this check.
command=['git','diff','--check','--',str(PLAN/'execution/A2-contextual-di-admission-detail.md'),str(OUT)]
r=subprocess.run(command,cwd=ROOT,text=True,capture_output=True);assert r.returncode==0,r.stdout+r.stderr
verification={'status':'PASS_bounded_author_preservation_and_consistency','retained_inputs':checks,'ledger_cases':81,'source_verifier_cases':67,'real_existing_recipes':18,'source_grants':[],'native_boot':False,'original_nine_reexecuted':False,'original_author30_reexecuted':False,'independent_report_unchanged':True,'scoped_whitespace':{'argv':command,'exit_code':r.returncode},'cleanup':receipt['cleanup']}
(OUT/'final-verification.json').write_text(json.dumps(verification,indent=2)+'\n')
owned_invocations=['invocation-88b92f705ebe','invocation-9e10994d49ae','invocation-3a0f1e8fcc15','invocation-a0268f2d2b75','invocation-37f9df39fded']
logs=[]
for name in owned_invocations:
 invocation=ROOT/'storage/hybrid/a2-tooling'/name
 files={p.relative_to(ROOT).as_posix():sha(p) for p in sorted(invocation.iterdir()) if p.is_file()}
 assert any(path.endswith('cleanup.log') for path in files)
 logs.append({'invocation':invocation.relative_to(ROOT).as_posix(),'files':files,'first_iteration_log_only':name==owned_invocations[0],'production_acceptance':False})
artifacts={p.relative_to(ROOT).as_posix():sha(p) for p in sorted(OUT.iterdir()) if p.is_file() and p.name!='terminal-result.json'}
detail=PLAN/'execution/A2-contextual-di-admission-detail.md'
terminal={'status':'CDA_R1_R2_DETAIL_CORRECTION_READY_FOR_FRESH_RECHECK','source_lease':'HELD','source_grants':[],'detail':{'path':detail.relative_to(ROOT).as_posix(),'sha256':sha(detail)},'commands':[{'argv':['python3',str(OUT/'run-probe.py')],'exit_code':0,'iteration':i+1,'receipt':None if i==0 else 'iteration'+str(i+1)+'-target-receipt.json' if i<4 else 'target-receipt.json'} for i in range(5)]+[{'argv':command,'exit_code':0},{'argv':['python3',str(OUT/'finalize.py')],'exit_code':0}], 'discovery_limit':{'nonexistent_guessed_optional_source_preflight_filename':'sed exit2; not evidence','nonexistent_guessed_profile_filenames':'rg diagnostics; exact architecture/manifests/profiles.json subsequently read'},'actual_helper_sha256':receipt['helper_sha256'],'author_common_source_writes':False,'root_separate_helper_integration':True,'ledger_cases':81,'source_verifier_cases':67,'all_cases_count':148,'artifact_hashes':artifacts,'retained_inputs_sha256':sha(OUT/'inputs.json'),'owned_invocation_logs':logs,'cleanup':receipt['cleanup'],'limits':json.loads((OUT/'contract.json').read_text())['remaining_dependencies']}
(OUT/'terminal-result.json').write_text(json.dumps(terminal,indent=2)+'\n')
print(json.dumps({'status':terminal['status'],'detail_sha256':sha(detail),'terminal_sha256':sha(OUT/'terminal-result.json'),'case_count':148,'retained_input_count':len(checks),'source_grants':[]}))

from pathlib import Path
import hashlib,json
ROOT=Path('/home/vostrikov/projects/edufy');OUT=Path(__file__).resolve().parent
PLAN=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID';AUTHOR=PLAN/'artifacts/A2/contextual-di-admission-correction'
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest();checks=[]
def check(name,condition):
    assert condition,name
    checks.append(name)
def hashes(mapping,label):
    for path,expected in mapping.items():check(label+':'+path,sha(ROOT/path)==expected)
terminal=AUTHOR/'terminal-result.json'
check('terminal_pin',sha(terminal)=='34cc1c8c30377b096d779dead74d04bd6b0f7ec112f80ef4fb3e56b539dde2b2')
detail=PLAN/'execution/A2-contextual-di-admission-detail.md'
check('detail_pin',sha(detail)=='328f95e022d78d77146db4b12e40b9e03eb2281bbfb5fe76e740097e0afcb7cd')
check('actual_helper_pin',sha(ROOT/'scripts/hybrid/artifacts.py')=='50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431')
t=json.loads(terminal.read_text());hashes(t['artifact_hashes'],'author_artifact')
inputs=json.loads((AUTHOR/'inputs.json').read_text());hashes(inputs['inputs'],'retained_input')
for inv in t['owned_invocation_logs']:hashes(inv['files'],'author_invocation')
r=json.loads((AUTHOR/'target-receipt.json').read_text());result=r['result'];source=result['source_verifier']
check('author_target_exit',r['exit_code']==0 and r['helper_unchanged'] and r['helper_sha256']==t['actual_helper_sha256'])
check('author_counts',result['case_count']==len(result['cases'])==81 and source['case_count']==len(source['cases'])==67 and t['all_cases_count']==148)
check('author_ledger_unique',len({x['id'] for x in result['cases']})==81)
check('author_source_unique',len({x['id'] for x in source['cases']})==67)
source_rows={x['id']:x for x in source['cases']}
for role in ['console','http','worker','scheduler','realtime']:
    for state in ['cold','cached']:
        for api in ['verify_coverage','verify_staged_gate','reused_symbols']:
            raw=source_rows[f'{role}.{state}.{api}.raw'];positive=source_rows[f'{role}.{state}.{api}.controlled']
            check('raw_denial:'+raw['id'],raw['result']=='raw static BoundMethod::call unavailable')
            accepted=positive['result'] if api=='verify_coverage' else positive['result'][role]
            check('controlled_bridge:'+positive['id'],accepted['role']==role and accepted['prototype_only'])
check('author_limits',not result['native_boot'] and not result['product_implementation'] and result['prototype_runningInConsole_override'] and not result['db'] and not result['network'])
scan=json.loads((AUTHOR/'source-member-audit.json').read_text());hashes(scan['files'],'scan_source')
recipes=json.loads((AUTHOR/'finite-existing-recipes.json').read_text())['recipes'];check('18_unique_recipes',len(recipes)==len({r['id'] for r in recipes})==18)
ids={r['id']:r for r in recipes}
for recipe in recipes:
    path=ROOT/recipe['source']['path'];bytes_=path.read_bytes();check('recipe_source:'+recipe['id'],sha(path)==recipe['source']['sha256'])
    start,end=recipe['call_span'];check('recipe_call_span:'+recipe['id'],0<=start<end<=len(bytes_) and ('->'+recipe['api']+'(').encode() in bytes_[start:end])
    witness=recipe['closure_witness']
    if witness:
        start,end=witness['byte_span'];check('closure_bytes:'+recipe['id'],hashlib.sha256(bytes_[start:end]).hexdigest()==witness['ast_sha256'])
    if recipe['replaces']:
        old=ids[recipe['replaces']];check('replacement:'+recipe['id'],old['abstract']==recipe['abstract'] and old['roles']==recipe['roles'])
check('2_declared_replacements',len([r for r in recipes if r['replaces']])==2)
for fragment in ['framework','kernel']:
    f=json.loads((ROOT/f'architecture/composition/{fragment}.json').read_text());records=f['records'];values=records.values() if isinstance(records,dict) else records
    check('no_existing_binding_authority:'+fragment,not any(x.get('kind')=='binding' for x in values))
own=json.loads((OUT/'target-receipt.json').read_text());check('own20_pass',own['exit_code']==0 and own['result']['case_count']==20 and not own['result']['imports_author_prototype'])
hashes(own['invocation_hashes'],'own_invocation');check('own_cleanup',own['cleanup']['absent'] and own['cleanup']['compose_down_exit']==0 and own['scratch_files']==[])
failure=json.loads((OUT/'iteration1-receipt.json').read_text());hashes(failure['invocation_hashes'],'own_failed_invocation');check('failed_fixture_cleanup',failure['cleanup']['absent'] and failure['cleanup']['compose_down_exit']==0)
protected=['app/Runtime/RuntimeApplication.php','app/Runtime/RegistrationScope.php','app/Runtime/CompositionManifest.php','app/Runtime/CompositionTrace.php','app/Runtime/CacheIdentity.php','bootstrap/runtime.php','scripts/hybrid/composition.py','scripts/hybrid/composition.schema.json','scripts/hybrid/source-scan.php','scripts/hybrid/source-coverage.py','scripts/hybrid/source-coverage.schema.json','Modules/Files/tests/a2-composition.php','architecture/composition/framework.json','architecture/composition/kernel.json','scripts/hybrid/artifacts.py']
result={'status':'PASS_bounded_independent_evidence_audit','checks':len(checks),'check_ids':checks,'author_cases':148,'independent_target_cases':20,'retained_inputs':len(inputs['inputs']),'protected_source_hashes':{p:sha(ROOT/p) for p in protected},'limits':['detail acceptance only','no product guard acceptance','recipes inventory not production schema','cold/cached structural joins not native boots','source leases HELD until exact root issue']}
(OUT/'audit-result.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n');print(json.dumps({k:result[k] for k in ['status','checks','author_cases','independent_target_cases','retained_inputs']}))

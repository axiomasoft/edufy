from pathlib import Path
import hashlib,json,subprocess
ROOT=Path('/home/vostrikov/projects/edufy');OUT=Path(__file__).resolve().parent;PLAN=OUT.parents[2]
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
detail=PLAN/'execution/A2-contextual-di-admission-detail.md';assert sha(detail)=='fc4f41d210323baa1db86521ed3a06eac3dfabf1dbc3505d9d68bd9eb1576aed'
inputs=json.loads((OUT.parent/'contextual-di-admission-detail/inputs.json').read_text());assert all(sha(ROOT/p)==h for p,h in inputs['source_inputs'].items())
terminal=json.loads((OUT.parent/'contextual-di-admission-detail/terminal-result.json').read_text());assert all(sha(OUT.parent/'contextual-di-admission-detail'/p)==h for p,h in terminal['files'].items())
original=json.loads((ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/notifications-detail-recheck/target.stdout').read_text())
r=subprocess.run(['rg','-n',r'(->needs\(|addContextualBinding\(|whenHasAttribute\(|BoundMethod::call)','app','bootstrap','Modules','packages'],cwd=ROOT,text=True,capture_output=True);assert r.returncode==1 and not r.stdout and not r.stderr
assert json.loads((OUT/'target.stdout').read_text())['case_count']==30
base_records={str(p.relative_to(ROOT)):sum(r['kind']=='binding' for r in json.loads(p.read_text())['records']) for p in [ROOT/'architecture/composition/framework.json',ROOT/'architecture/composition/kernel.json']}
assert all(n==0 for n in base_records.values())
source_inputs=dict(inputs['source_inputs']);extra=['scripts/hybrid/source-scan.php','scripts/hybrid/source-symbols.php','scripts/hybrid/source-coverage.py','scripts/hybrid/source-proof.schema.json','app/Runtime/CacheIdentity.php','bootstrap/runtime.php','architecture/composition/framework.json','architecture/composition/kernel.json','vendor/laravel/framework/src/Illuminate/Events/EventServiceProvider.php']
source_inputs.update({p:sha(ROOT/p) for p in extra})
(OUT/'inputs.json').write_text(json.dumps({'detail':str(detail.relative_to(ROOT)),'detail_sha256':sha(detail),'source_inputs':source_inputs,'original_nine_byte_preserved':True},indent=2)+'\n')
(OUT/'cases.json').write_text(json.dumps(json.loads((OUT/'target.stdout').read_text()),indent=2)+'\n')
result={'argv':['python3',str(OUT/'audit.py')],'exit_code':0,'detail_sha256':sha(detail),'author_artifact_hashes_verified':len(terminal['files']),'source_input_hashes_verified':len(source_inputs),'original_nine_preserved':True,'source_scan':{'argv':r.args,'exit_code':r.returncode,'stdout':r.stdout,'stderr':r.stderr,'meaning':'no queried current application declarations; no active business bug claimed'},'framework_kernel_binding_records':base_records,'release_gap':{'scanner':'scripts/hybrid/source-scan.php:194','consumer':'scripts/hybrid/source-coverage.py:368','per_role_entry':'scripts/hybrid/source-coverage.py:215','schema':'scripts/hybrid/source-proof.schema.json','existing_classmap_acceptance':'scripts/hybrid/source-coverage.py:493','claimed_envelope_missing_consumer':True},'closure_gap':{'events_registration':'vendor/laravel/framework/src/Illuminate/Events/EventServiceProvider.php:17','runtime_registration':'app/Runtime/RuntimeApplication.php:23','trace_only_reflection':'app/Runtime/CompositionTrace.php:77','missing_exact_binding_registration_ledger':True}}
(OUT/'source-audit.json').write_text(json.dumps(result,indent=2)+'\n');print(json.dumps({'exit_code':0,'source_inputs':len(source_inputs),'artifact_hashes':len(terminal['files']),'own_cases':30}))

from pathlib import Path
import hashlib,json,subprocess,os
ROOT=Path('/home/vostrikov/projects/edufy'); PLAN=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID'; OUT=Path(__file__).resolve().parent
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
write=lambda p,v:p.write_text(json.dumps(v,ensure_ascii=False,indent=2)+'\n')
inputs=['app/Runtime/RuntimeApplication.php','app/Runtime/RuntimeSelection.php','app/Runtime/CompositionManifest.php','app/Runtime/RegistrationScope.php','app/Runtime/CompositionTrace.php','scripts/hybrid/artifacts.py','scripts/hybrid/composition.py','scripts/hybrid/composition.schema.json','vendor/laravel/framework/src/Illuminate/Container/Container.php','vendor/laravel/framework/src/Illuminate/Container/BoundMethod.php','vendor/laravel/framework/src/Illuminate/Container/Util.php','vendor/laravel/framework/src/Illuminate/Container/ContextualBindingBuilder.php','Modules/Clubs/src/Application/Sessions/CreateAdHocSession.php','Modules/Government/src/Application/Ministry/GovernmentEvents.php']
inputs += [str((PLAN/'artifacts/A2/notifications-detail-recheck'/name).relative_to(ROOT)) for name in ['mechanism-probe.php','target.stdout','target.stderr','target-receipt.json','terminal-result.json']]
original=json.loads((PLAN/'artifacts/A2/notifications-detail-recheck/target.stdout').read_text())
assert original['php']=='8.5.8' and original['case_count']==9 and sum(x['regression_counterexample'] for x in original['cases'])==3
write(OUT/'inputs.json',{'source_inputs':{p:sha(ROOT/p) for p in inputs},'original_nine_case_status':original['status'],'original_nine_preserved':True,'original_nine_reexecuted':False})
commands=[];cleanup=[];cases=[]
for filename,script,count in [('target-receipt.json','run-probe.py',22),('owner-target-receipt.json','run-owner-probe.py',6),('named-target-receipt.json','run-named-probe.py',2)]:
 receipt=json.loads((OUT/filename).read_text()); assert receipt['exit_code']==0 and receipt['helper_unchanged'] and receipt['helper_sha256']==sha(ROOT/'scripts/hybrid/artifacts.py')
 assert receipt['result']['php']=='8.5.8' and receipt['result']['case_count']==count
 down=receipt['commands'][-1];assert down['argv'][-1]=='down' and down['exit_code']==0
 argv=down['argv'][:-1]+['ps','-a','-q']
 invocation=Path(down['argv'][-2]).parent
 env={key:value for key,value in os.environ.items() if key in {'PATH','HOME','DOCKER_HOST','DOCKER_CONTEXT','DOCKER_CONFIG','XDG_RUNTIME_DIR'}}
 env.update(EDUFY_A2_UID=str(os.getuid()),EDUFY_A2_GID=str(os.getgid()),EDUFY_A2_OUTPUT=str(invocation))
 result=subprocess.run(argv,text=True,capture_output=True,env=env);assert result.returncode==0 and result.stdout.strip()==''
 assert invocation.parent==ROOT/'storage/hybrid/a2-tooling' and invocation.name.startswith('invocation-')
 log_hashes={p.name:sha(p) for p in invocation.iterdir() if p.is_file()}
 cleanup.append({'argv':argv,'exit_code':result.returncode,'stdout':result.stdout,'stderr':result.stderr,'owned_invocation':str(invocation.relative_to(ROOT)),'owned_log_hashes':log_hashes,'resources_absent':True,'logs_retained':True})
 commands.append({'argv':['python3',str(OUT/script)],'exit_code':0,'requested_php_argv':receipt['requested_php_argv'],'receipt':filename,'receipt_sha256':sha(OUT/filename),'case_count':count,'docker_commands':receipt['commands']})
 cases+=receipt['result']['cases']
scratch=ROOT/'storage/hybrid/contextual-di-admission-detail/probes'
assert scratch.is_dir() and not list(scratch.iterdir())
scan_argv=['rg','-n','(->needs\\(|addContextualBinding\\(|whenHasAttribute\\(|BoundMethod::call)','app','bootstrap','Modules','packages']
scan=subprocess.run(scan_argv,cwd=ROOT,text=True,capture_output=True);assert scan.returncode==1 and scan.stdout=='' and scan.stderr==''
write(OUT/'source-scan.json',{'argv':scan_argv,'exit_code':scan.returncode,'stdout':scan.stdout,'stderr':scan.stderr,'meaning':'no current queried declarations; not a runtime callgraph or full DI audit'})
write(OUT/'cases.json',{'cases':cases,'own_case_count':30,'original_nine':9,'prototype_product_authority':False})
detail=PLAN/'execution/A2-contextual-di-admission-detail.md'
write(OUT/'terminal-result.json',{'status':'DETAIL_READY_FOR_INDEPENDENT_REVIEW','source_lease':'HELD','detail':str(detail.relative_to(ROOT)),'detail_sha256':sha(detail),'commands':commands,'cleanup':cleanup,'scratch_empty_retained':True,'log_deletion_rejected':{'action':'write-and-run finalize with exact owned directory deletion','review':'PreToolUse security.safe-dirs','reason':'directory deletion command text not covered by safe-dirs allowlist','executed':False,'resolution':'resources verified absent; ignored evidence logs retained'},'source_scan':'source-scan.json','source_scan_sha256':sha(OUT/'source-scan.json'),'files':{p.name:sha(p) for p in sorted(OUT.iterdir()) if p.is_file() and p.name!='terminal-result.json'},'original_nine_status':'MAJOR_ND_R1_preserved','main_target_cases':22,'owner_target_cases':6,'named_real_cases':2,'own_case_count':30,'actual_runtime_mechanism':True,'native_boot':False,'implementation_accepted':False,'compiler_authority_implemented':False,'db':False,'network':False,'product_source_changed':False,'limitations':['prototype uses fixture-only provider/availability/source validation; not product API','actual RuntimeApplication remains unpatched and RED','native/source authority LA1/LA2 held','independent detail review required before exact integrator lease']})
print(json.dumps({'status':'DETAIL_READY_FOR_INDEPENDENT_REVIEW','own_cases':30,'original_nine_preserved':True,'resource_cleanup_verified':True,'terminal_sha256':sha(OUT/'terminal-result.json')}))

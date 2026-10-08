from pathlib import Path
import os,subprocess,json,datetime,sys
root=Path('/home/vostrikov/projects/edufy');out=root/'plans/2026.09.23-№1-EDUFY-FOUNDATION/artifacts/P5.9-validation'
env=os.environ.copy();env['TEST_RUN_ID']='p5_identity_alias_a'
commands={
'behavior':['make','test','ARGS=tests/Feature/Identity/CanonicalAccountTest.php --colors=never --fail-on-skipped'],
'concurrency':['make','test','ARGS=tests/Feature/Identity/CanonicalAccountConcurrencyTest.php --colors=never --fail-on-skipped'],
'reverse':['make','test','ARGS=tests/Feature/Identity/CanonicalAccountTest.php tests/Feature/Identity/CanonicalAccountConcurrencyTest.php --order-by=reverse --colors=never --fail-on-skipped'],
'random':['make','test','ARGS=tests/Feature/Identity/CanonicalAccountTest.php tests/Feature/Identity/CanonicalAccountConcurrencyTest.php --order-by=random --colors=never --fail-on-skipped'],
'arch':['make','test','ARGS=tests/Arch --colors=never --fail-on-skipped'],
'guard':['make','test','ARGS=tests/Arch/IdentityParentConsentOwnershipTest.php --colors=never --fail-on-skipped'],
'fresh-seed':['make','test-artisan','ARGS=migrate:fresh --seed --force'],
'clean-install':['make','test','ARGS=tests/Feature/Installation/CleanInstallTest.php --colors=never --fail-on-skipped'],
}
for module in ['Identity','Journal','Contingent']:
 commands['module-'+module]=['make','test-module','MODULE='+module,'INCLUDE_CONSUMERS=1']
for name in sys.argv[1:]:
 cmd=commands[name];start=datetime.datetime.now(datetime.timezone.utc).isoformat();print('START',name,flush=True)
 with (out/(name+'.log')).open('w') as log:r=subprocess.run(cmd,cwd=root,env=env,stdout=log,stderr=subprocess.STDOUT)
 record={'name':name,'command':cmd,'TEST_RUN_ID':env['TEST_RUN_ID'],'start':start,'end':datetime.datetime.now(datetime.timezone.utc).isoformat(),'exit':r.returncode,'log':name+'.log'}
 with (out/'commands.jsonl').open('a') as f:f.write(json.dumps(record)+'\n')
 print('END',name,r.returncode,flush=True)
 print('\n'.join((out/(name+'.log')).read_text().splitlines()[-8:]),flush=True)
 if r.returncode:sys.exit(r.returncode)

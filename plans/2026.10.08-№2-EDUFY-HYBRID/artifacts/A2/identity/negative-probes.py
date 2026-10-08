from pathlib import Path
import json,sys
ROOT=Path(__file__).resolve().parents[5];sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import target_php
out=Path(__file__).resolve().parent;results=[]
def mutate(name,path,old,new,expected,args=[]):
 original=path.read_bytes();text=original.decode();assert old in text
 try:
  path.write_text(text.replace(old,new))
  command=[str(out/'probe.php'),'http',*args];r=target_php(command,out);(out/(name+'.log')).write_text(r.stdout+r.stderr)
  outcome={'mutation':name,'literal_php_argv':command,'exit':r.returncode,'expected_error':expected,'rejected':r.returncode!=0 and expected in r.stdout+r.stderr};results.append(outcome)
  if not outcome['rejected']:raise RuntimeError('Mutation survived: '+name+' '+r.stdout+r.stderr)
 finally:path.write_bytes(original)
stage=out/'probe-tree'
mutate('negative-settings-gate',stage/'Modules/Identity/src/IdentityServiceProvider.php',"$this->app->make(CompositionManifest::class)->requireCapability('identity.school_memberships');",'// owner negative removed early gate','DB effect forbidden.', ['refresh-mutated-callback-hash'])
mutate('negative-stale-provider-callback',stage/'Modules/Identity/src/IdentityServiceProvider.php',"$this->app->make(CompositionManifest::class)->requireCapability('identity.school_memberships');",'// stale callback source','Foreign or changed local registration callback.')
mutate('negative-direct-method-gate',stage/'Modules/Identity/src/Application/Authorization/ExplicitSchoolContextResolver.php',"app(CompositionManifest::class)->requireCapability('identity.school_context');",'// direct method gate removed','DB effect forbidden.')
mutate('negative-wrong-envelope',stage/'Modules/Identity/src/Infrastructure/Composition/UnavailableSchoolMembershipReader.php','B2_C1_membership_protocol_pending','wrong-reason','FAIL: membership.schoolIds exact envelope')
(out/'negative-probes.json').write_text(json.dumps({'status':'all_bounded_owner_mutations_rejected','results':results},ensure_ascii=False,indent=2)+'\n');print(json.dumps({'status':'all_bounded_owner_mutations_rejected','mutations':len(results)}))

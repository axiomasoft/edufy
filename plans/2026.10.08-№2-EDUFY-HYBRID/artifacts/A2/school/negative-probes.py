from pathlib import Path
import sys,json
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent;sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import target_php
cases=[]
for name,path,mutate,witness in [
 ('stale-provider-callback','Modules/SchoolOrg/src/SchoolOrgServiceProvider.php',lambda s:s+'\n// deliberate stale source mutation\n','Foreign or changed local registration callback'),
 ('submission-resolve-before-admission','Modules/Journal/src/Domain/Fsm/SubmissionMachine.php',lambda s:s.replace("            app(CompositionManifest::class)->requireCapability('school.journal.submission.policy');\n",'',1),'Collaborator resolved before admission'),
 ('wrong-onboarding-envelope','Modules/SchoolOrg/src/Application/Onboarding/EnsureSchool.php',lambda s:s.replace("requireCapability('school.onboarding.create')","requireCapability('school.onboarding.WRONG')"),'exact envelope')]:
 p=ROOT/'storage/hybrid/school-owner/probe-tree'/path;before=p.read_bytes()
 try:
  p.write_text(mutate(before.decode()));args=[str(OUT/'probe.php'),'http'];r=target_php(args,OUT);cases.append({'name':name,'literal_php_argv':args,'exit':r.returncode,'expected_witness':witness,'rejected':r.returncode!=0 and witness in r.stdout+r.stderr,'stdout':r.stdout,'stderr':r.stderr})
 finally:p.write_bytes(before)
(OUT/'negative-probes.json').write_text(json.dumps({'scope':'actual bounded provider/entrypoint mutations, full source proof mutations pending','cases':cases},indent=2)+'\n')
print(json.dumps({'cases':len(cases),'rejected':sum(c['rejected']for c in cases)}));raise SystemExit(0 if all(c['rejected']for c in cases)else 1)

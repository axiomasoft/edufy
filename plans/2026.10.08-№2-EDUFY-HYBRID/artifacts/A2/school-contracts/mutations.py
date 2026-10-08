from pathlib import Path
import sys,json,hashlib
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent;sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import target_php
stage=ROOT/'storage/hybrid/school-contracts/probe-tree'
member=stage/'Modules/Contingent/src/Infrastructure/SchoolMembershipEloquentReader.php';crisis=stage/'Modules/Contingent/src/Infrastructure/CrisisStakeholderEloquentReader.php';dto=stage/'packages/contracts/identity/src/SchoolMembershipData.php'
guard="        app(CompositionManifest::class)->requireCapability('school.identity.parent_relationships');\n"
changes=[('membership-schoolIds-before-query',member,lambda b:b.replace(guard.encode(),b'',1)),('membership-inSchool-before-resolution',member,lambda b:b[:b.rfind(guard.encode())]+b[b.rfind(guard.encode())+len(guard.encode()):]),('crisis-mixed-roles-before-resolution',crisis,lambda b:b.replace(b"in_array('legal_representative', $roles, true)",b"$roles === ['legal_representative']",1)),('DTO-derived-membership',dto,lambda b:b.replace(b'$this->positions !== []',b'false'))]
receipts=[]
for name,path,mutate in changes:
 original=path.read_bytes();mutant=mutate(original)
 if mutant==original:raise RuntimeError('mutation did not apply '+name)
 try:
  path.write_bytes(mutant);args=[str(OUT/'probe.php'),'http'];r=target_php(args,OUT);(OUT/('negative-'+name+'.log')).write_text(r.stdout+r.stderr);receipts.append({'id':name,'source':path.relative_to(stage).as_posix(),'original_sha256':hashlib.sha256(original).hexdigest(),'mutant_sha256':hashlib.sha256(mutant).hexdigest(),'exit':r.returncode,'literal_php_argv':args,'output':r.stdout+r.stderr,'rejected':r.returncode!=0})
  if r.returncode==0:raise RuntimeError('surviving negative '+name)
 finally:path.write_bytes(original)
(OUT/'negative-receipts.json').write_text(json.dumps(receipts,indent=2)+'\n');print(json.dumps({'rejected':len(receipts),'restored':True}))

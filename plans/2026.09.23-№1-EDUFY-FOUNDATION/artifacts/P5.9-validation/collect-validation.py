from pathlib import Path
import json,re,hashlib,shutil,xml.etree.ElementTree as ET
p=Path(__file__).resolve().parent
root=p.parents[3]
checks={r['name']:r for r in map(json.loads,(p/'commands.jsonl').read_text().splitlines())}
names=['create','preflight','behavior','concurrency','reverse','random','module-Identity','module-Journal','module-Contingent','arch','fresh-seed','clean-install','pint','phpstan']
assert all(n in checks and checks[n]['exit']==0 for n in names), {n:checks.get(n) for n in names if n not in checks or checks[n]['exit']!=0}
revision=json.loads((p/'revision.json').read_text())
assert all(hashlib.sha256((root/f).read_bytes()).hexdigest()==h for f,h in revision['files'].items()), 'Revision changed'
rows=[]
for n in names:
 row=checks[n].copy();log=(p/row['log']).read_text();plain=re.sub(r'\x1b\[[0-9;]*m','',log)
 row['log_sha256']=hashlib.sha256((p/row['log']).read_bytes()).hexdigest()
 seed=re.search(r'Random Order Seed: (\d+)',plain)
 if seed:row['seed']=int(seed[1])
 stats=re.search(r'Tests:\s+(\d+) passed \((\d+) assertions\)',plain)
 if stats:
  row.update(tests=int(stats[1]),assertions=int(stats[2]),skips=0)
 if n.startswith('module-'):
  module=n[7:];src=root/'storage/framework/testing/runs/p5_identity_alias_a/module-runner'/f'{module.lower()}-consumers'
  dest=p/(n+'-evidence');shutil.copytree(src,dest,dirs_exist_ok=True)
  xml=ET.parse(dest/'junit.xml').getroot();cases=list(xml.iter('testcase'))
  assert not list(xml.iter('skipped')) and not list(xml.iter('failure')) and not list(xml.iter('error')),n
  result=json.loads((dest/'result.json').read_text());assert len(cases)==result['test_ids']
  row.update(tests=len(cases),skips=0,assertions=sum(int(c.attrib.get('assertions','0')) for c in cases),test_ids_evidence=n+'-evidence/junit.xml')
 if n in ['behavior','concurrency','reverse','random','arch','clean-install']:
  assert row.get('tests',0)>0,n
 rows.append(row)
validation={'item':'P5.9','status':'ACCEPTANCE_GREEN_CLEANUP_PENDING','mode':'owner-directed-direct-execution','authority':'decisions/D8-no-further-design-gate.md','run_id':json.loads((p/'run.json').read_text())['run_id'],'head':revision['head'],'revision':'revision.json','revision_matches_current':True,'php_manifest':'php-files.txt','baseline':'baseline.json','checks':rows,'test_layout_note':'Identity module ran the identical SQL guard assertion at its original CanonicalAccountGuardTest location. The final placement in IdentityParentConsentOwnershipTest is covered by the final full Architecture run; production revision was unchanged.','scope':'P5.9 only; P5.10 not started; P5.5 attempt 2 unchanged'}
(p/'validation.json').write_text(json.dumps(validation,indent=2,ensure_ascii=False)+'\n')
print(json.dumps([{k:v for k,v in r.items() if k in ['name','exit','tests','assertions','skips','seed']} for r in rows],indent=2))

"""Read saved execution evidence; never infer whole-source GREEN from test success."""
from pathlib import Path
import hashlib
import json
import re
import subprocess
import xml.etree.ElementTree as ET

A=Path(__file__).resolve().parent
ROOT=A.parents[4]
def sha(path): return hashlib.sha256(path.read_bytes()).hexdigest()
def counts(path):
 root=ET.parse(path).getroot()
 suite=root if root.tag=='testsuite' else root.find('testsuite')
 return {k:int(suite.get(k,'0')) for k in ['tests','assertions','failures','errors','skipped']}
manifest=json.loads((A/'final-source-manifest.json').read_text())
drift=[p for p,h in manifest.items() if sha(ROOT/p)!=h]
assert not drift, drift
commands=[json.loads(x) for x in (A/'commands.jsonl').read_text().splitlines()]
assert len(commands)==10 and all(c['exit']==0 for c in commands)
for c in commands: assert sha(A/c['log'])==c['log_sha256']
modules={}
for name in ['Analytics','Government','Platform','Files','Notifications']:
 folder=A/('module-'+name)
 result=json.loads((folder/'result.json').read_text())
 statistics=counts(folder/'junit.xml')
 assert result['exit_code']==0 and not any(statistics[k] for k in ['failures','errors','skipped'])
 assert statistics['tests']==result['test_ids']
 modules[name]={'command':['make','test-module','MODULE='+name,'INCLUDE_CONSUMERS=1'],
 'TEST_RUN_ID':'p5_close_a','exit':0,**statistics,'evidence':folder.name,
 'junit_sha256':sha(folder/'junit.xml'),'revision_sha256':sha(folder/'revision.json'),
 'revision': 'initial selected sources, before bounded Government/Notifications edits' if name=='Platform' else 'final selected sources',
 'result':result}
ledger=json.loads((A/'clause-ledger.json').read_text())
assert ledger['result']=='RED'
checks={}
for name in ['pint-receipt','phpstan-receipt','structural-check','reconcile-final','diff-check','cleanup']:
 assert int((A/(name+'.exit')).read_text())==0
 checks[name]={'exit':0,'log':name+'.log','log_sha256':sha(A/(name+'.log'))}
value={'schema':'edufy-p55-acceptance/v1','result':'RED','attempt':2,'run_id':ledger['run_id'],
 'head':subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip(),
 'worktree':'preexisting dirty overlay preserved; no commit made',
 'selected_source_manifest':{'path':'final-source-manifest.json','sha256':sha(A/'final-source-manifest.json'),'files':len(manifest),'drift':drift},
 'modules':modules,'final_commands':commands,'checks':checks,
 'check_commands':[json.loads(x) for x in (A/'final-check-commands.jsonl').read_text().splitlines()],
 'ledger':{'path':'clause-ledger.json','sha256':sha(A/'clause-ledger.json'),'counts':ledger['counts']},
 'acceptance_gaps':['B1: INV-113 required report counters','B2: INV-130 dashboard/export authority and synchronous read audit','B3: FSM-09 AC-7 debt deadline in parent notification','B4: INV-48 reservation carrier and TTL predicate conflict','D1: INV-138 metadata retention/OQ-1 source disposition','208 missing-full-clause-proof rows; evidence gaps, not all reproduced product defects'],
 'bounded_repairs':['Government grade count includes students sharing a class','Government historical class membership survives later transfer'],
 'new_acceptance':['FSM-01 AC-1 real parent activation delivery','FSM-04 AC-1 real parent expulsion delivery and parallel-school preservation'],
 'development_failures':{'counts-reproduction':'two expected failures against original builder; fixed and rerun','notifications fixture':'unconfigured default external drivers; explicit in-app preferences used','query draft':'tenant SQL guard rejected ambiguous OR; rewritten as two scoped queries without bypass','static analysis':'nullable enum and mixed array errors corrected; final checks pass'},
 'evidence_limits':['structural-check is the earlier bounded producer checkpoint; its new_application_test_runs=0 excludes acceptance runs recorded here','Platform revision precedes bounded edits; affected Government/Notifications suites rerun on final bytes','Selected manifest is not full transitive dependency certification','Known legacy framework warnings may be normalized by existing test runner; no warnings-zero claim','In-app delivery tested; external push/email transport not certified','Assertion extraction and source links do not independently certify all compound clauses'],
 'resource':{'id':'p5_close_a','cleanup_exit':0},'P6_started':False,'runtime_admission_claimed':False,
 'design_gate':'D8 direct execution; no new design/audit admission',
 'delegation':{'model':'gpt-6-luna','task':'routine documentation','authority':'explicit user request'},'token_cost_telemetry':None}
(A/'validation.json').write_text(json.dumps(value,ensure_ascii=False,indent=2)+'\n')
print(json.dumps({'result':'RED','modules':{k:{x:v[x] for x in ['tests','assertions','failures','errors','skipped']} for k,v in modules.items()},'ledger':ledger['counts'],'selected_files':len(manifest)},ensure_ascii=False))

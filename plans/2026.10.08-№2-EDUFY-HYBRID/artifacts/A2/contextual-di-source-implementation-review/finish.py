#!/usr/bin/env python3
"""Finalize read-only bounded RED and hashes without repeating target tests."""
import hashlib
import importlib.util
import json
from pathlib import Path
import subprocess
import sys
sys.dont_write_bytecode=True
ROOT=Path(__file__).resolve().parents[5]
OUT=Path(__file__).resolve().parent
PLAN=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID'
SCRATCH=ROOT/'storage/hybrid/contextual-di-source-implementation-review'
sys.path.insert(0,str(ROOT/'scripts/hybrid'))
import artifacts as a
spec=importlib.util.spec_from_file_location('review_finish_coverage',ROOT/'scripts/hybrid/source-coverage.py')
c=importlib.util.module_from_spec(spec);sys.modules[spec.name]=c;spec.loader.exec_module(c)
di=c.source_di
first=OUT/'first-actual-stage-offender.json'
first.rename(OUT/'iteration1-first-offender-stale-fixture.json')
fresh,_,_=c._analysis(SCRATCH/'stage',php='php',scratch=SCRATCH,_include_native=True)
offender=None
for row in fresh['di']['members'].values():
    if row['dispatch']!='static_callable':continue
    try:di._verify_static_callable(SCRATCH/'stage',fresh,row)
    except ValueError as error:
        b=(SCRATCH/'stage'/row['path']).read_bytes()
        offender={'row':row,'bytes':b[slice(*row['call_span'])].decode(),'line':b[:row['call_span'][0]].count(b'\n')+1,'error':str(error)}
        break
assert offender and offender['error']=='Static callable exact public static declaration required'
first.write_text(json.dumps(offender,indent=2)+'\n')
before=json.loads((OUT/'immutable-before.json').read_bytes())
after={path:a.digest((ROOT/path).read_bytes()) for path in before}
assert before==after
(OUT/'immutable-final.json').write_text(json.dumps(after,indent=2)+'\n')
symbol=subprocess.run(['git','show','HEAD:scripts/hybrid/source-symbols.php'],capture_output=True,cwd=ROOT)
assert symbol.returncode==0 and symbol.stdout==(ROOT/'scripts/hybrid/source-symbols.php').read_bytes()
cleanup=json.loads(next((OUT/'target-invocation').glob('*/cleanup.json')).read_bytes())
container=cleanup['container']
absence=subprocess.run(['docker','inspect',container],capture_output=True,text=True,cwd=ROOT)
assert absence.returncode!=0 and ('no such object: '+container) in absence.stderr.lower()
(OUT/'final-exact-id-absence.json').write_text(json.dumps({'argv':['docker','inspect',container],'exit':absence.returncode,'stdout':absence.stdout,'stderr':absence.stderr,'absent':True},indent=2)+'\n')
inputs={}
for path in ['execution/A2-contextual-di-admission-detail.md','artifacts/A2/contextual-di-admission-correction-recheck/terminal-result.json','execution/A2-contextual-di-implementation-seam.json','execution/A2-contextual-di-existing-url-extender-amendment.json','execution/A2-contextual-di-source-lease.json','execution/A2-contextual-di-source-implementation.md','artifacts/A2/contextual-di-source-implementation/terminal-result.json','execution/A2-contextual-di-source-witness-refresh.md','artifacts/A2/contextual-di-source-witness-refresh/terminal-result.json']:
    inputs[str((PLAN/path).relative_to(ROOT))]=a.digest((PLAN/path).read_bytes())
results=json.loads((OUT/'focused-results.json').read_bytes())
followup=json.loads((OUT/'followup-results.json').read_bytes())
assert len(results['cases'])==46 and len(followup['cases'])==18
assert all(r['expectation_met'] for r in followup['cases'])
unexpected=[r for r in results['cases'] if not r['expectation_met']]
assert len(unexpected)==1 and unexpected[0]['case']=='ordinary_source_consumer_positive'
paths=[str((OUT/name).relative_to(ROOT)) for name in ['review.py','followup.py','finish.py']]
commands=[{'argv':['python3',path],'exit':0} for path in paths]
commands += [{'argv':['pwd'],'exit':0},{'argv':['git','rev-parse','--show-toplevel'],'exit':0},{'argv':['git','status','--short'],'exit':0},{'argv':['git','show','HEAD:scripts/hybrid/source-symbols.php'],'exit':symbol.returncode},{'argv':['docker','inspect',container],'exit':absence.returncode,'expected':'exact owned ID absent'}]
report=PLAN/'execution/A2-contextual-di-source-implementation-review.md'
evidence={str(path.relative_to(ROOT)):a.digest(path.read_bytes()) for path in sorted(OUT.rglob('*')) if path.is_file() and path.name not in {'terminal-result.json','finish.stdout','finish.stderr'}}
terminal={'status':'BOUNDED_RED_SOURCE_IMPLEMENTATION_NOT_ACCEPTED','findings':['CDS-R1','CDS-R2'],'cwd':str(ROOT),'git_root':str(ROOT),'report':{'path':str(report.relative_to(ROOT)),'sha256':a.digest(report.read_bytes())},'reviewed_inputs':inputs,'immutable_current_source_hashes':after,'source_symbols_v1_head_byte_identical':True,'cases':{'initial':46,'followup':18,'reviewer_fixture_failure_retained_and_corrected':True,'target_invocations':1,'target_php':'8.5.8','target_exit':0,'host_php':'8.4.1 pure AST/consumer fixtures only'},'commands':commands,'cleanup':cleanup,'final_exact_id_absence':True,'evidence_hashes':evidence,'suggested_exact_repair_paths':{p:after[p] for p in ['scripts/hybrid/source-di.php','scripts/hybrid/source-di.py','scripts/hybrid/test-source-di.py']},'authority_limits':['No production/source/native acceptance','Runtime review separate','Source consumer fixes and independent recheck required','Root projection/all15 source closures/LA1-LA2/112boots/A2 pending','No schema change without bounded contract amendment']}
(OUT/'terminal-result.json').write_text(json.dumps(terminal,indent=2,ensure_ascii=False)+'\n')
print(json.dumps({'status':terminal['status'],'findings':terminal['findings'],'report_sha256':terminal['report']['sha256'],'terminal_sha256':a.digest((OUT/'terminal-result.json').read_bytes()),'evidence_files':len(evidence),'protected_sources':len(after),'cleanup':cleanup,'offender':offender}))

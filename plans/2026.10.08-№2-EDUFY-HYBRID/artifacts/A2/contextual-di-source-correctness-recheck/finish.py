#!/usr/bin/env python3
"""Record completed evidence and exact cleanup, without replaying any invocation."""
import hashlib,json,subprocess
from pathlib import Path
ROOT=Path(__file__).resolve().parents[5]; OUT=Path(__file__).resolve().parent
def h(path):return hashlib.sha256(path.read_bytes()).hexdigest()
def write(name,value):(OUT/name).write_text(json.dumps(value,indent=2,ensure_ascii=False)+'\n')
d=json.loads((OUT/'results.json').read_bytes()); ids=[r['cleanup']['container'] for r in d['invocations']]
assert len(ids)==29 and len(set(ids))==29
cmd=['docker','inspect',*ids];r=subprocess.run(cmd,capture_output=True,text=True)
assert r.returncode==1 and json.loads(r.stdout)==[] and all(cid in r.stderr for cid in ids)
write('exact-cleanup-absence.json',{'command':cmd,'exit':r.returncode,'stdout':r.stdout,'stderr':r.stderr,'all_exact_owned_ids_absent':True,'owned_ids':ids})
before=json.loads((OUT/'inputs-before.json').read_bytes());after={p:h(ROOT/p) for p in before};assert before==after
write('inputs-after.json',after)
symbols=subprocess.run(['git','show','HEAD:scripts/hybrid/source-symbols.php'],capture_output=True)
assert symbols.returncode==0 and hashlib.sha256(symbols.stdout).hexdigest()==before['scripts/hybrid/source-symbols.php']
fix=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/contextual-di-source-correctness-fix'
assert json.loads((OUT/'remaining-eleven.json').read_bytes())==json.loads((fix/'remaining-genuine-dispatch-dependencies.json').read_bytes())
write('frozen-author-inputs.json', {str(p.relative_to(ROOT)):h(p) for p in [fix/'terminal-result.json',fix/'evidence-index.json',ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/execution/A2-contextual-di-source-correctness-fix.md']})
d.update(immutable_inputs=True,owned_ids=ids,unexpected=[row for row in d['cases'] if not row['met']],source_symbols_equal_HEAD=True,technical_remaining_matches_frozen_author=True)
write('results.json',d)
write('literal-command-exits.json',[
 {'command':"PYTHONDONTWRITEBYTECODE=1 python3 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/contextual-di-source-correctness-recheck/recheck.py'",'exit':1,'scope':'20 completed cases and29 isolated target invocations; final cleanup bookkeeping KeyError: container_id; actual receipt key is container; no replay'},
 {'command':"PYTHONDONTWRITEBYTECODE=1 python3 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/contextual-di-source-correctness-recheck/finish.py'",'exit':0,'scope':'recorded completed cases, exact29ID absence and unchanged inputs; no target replay'},
 {'command':cmd,'exit':r.returncode,'scope':'all29 exact owned IDs absent'},
 {'command':['git','show','HEAD:scripts/hybrid/source-symbols.php'],'exit':symbols.returncode,'scope':'original source-symbols v1 bytes equal current'}])
print(json.dumps({'cases':len(d['cases']),'unexpected':[row['case'] for row in d['unexpected']],'target_invocations':len(ids),'all_exact_owned_ids_absent':True,'immutable_inputs':True}))

import json, hashlib, re
from pathlib import Path
from task import plan_downstream,plan_recovery,plan_bundle,plan_weight,plan_readiness,task_contract
r=Path('plans/2026.09.23-№1-EDUFY-FOUNDATION').resolve();repo=r.parent.parent
items=plan_downstream._all_items(r);positions=plan_recovery._positions(r)
errors=[];missing=[];records=[];unresolved=[]
for item,fields in items.items():
 if positions.get(item,{}).get('result') in {'closed-green','closed-deviations'}:continue
 for field in ('Inputs','Required Reads'):
  for ordinal,raw in enumerate(plan_bundle._raw_entries(fields.get(field,''),field),1):
   candidates=[token for token,declared in plan_weight.path_candidates(raw) if declared]
   if not candidates:
    unresolved.append({'item':item,'field':field,'ordinal':ordinal,'raw':raw});continue
   for token in candidates:
    source=plan_weight.resolve_candidate(token,(r,repo))
    if not source:
     # Match future files to explicit owning Files declaration; short plan paths resolve plan-first.
     producers=[]
     for owner,f in items.items():
      paths=[p for p,_ in plan_weight.path_candidates(f.get('Files',''))]
      prefix='plans/'+r.name+'/'
      normalized=token.removeprefix(prefix)
      if any(x.removeprefix(prefix)==normalized for x in paths):producers.append(owner)
     rec={'item':item,'field':field,'ordinal':ordinal,'token':token,'producers':producers}
     missing.append(rec)
     if not producers:errors.append({'kind':'missing-unowned-future',**rec})
     continue
    for selector in plan_bundle._selectors(raw):
     try:selected=plan_bundle._selected_bytes(source.read_bytes(),selector,source)
     except Exception as e:
      errors.append({'item':item,'field':field,'ordinal':ordinal,'token':token,'selector':selector,'error':str(e)})
     else:records.append({'item':item,'field':field,'ordinal':ordinal,'token':token,'selector':selector,'sha256':hashlib.sha256(source.read_bytes()).hexdigest(),'selected_sha256':hashlib.sha256(selected).hexdigest()})
# All graph dependencies, including repairs -> reconciliation, must be acyclic.
edges={item:sorted(plan_recovery._dependencies(r,item,items)) for item in items}
seen=set();active=set()
def visit(item):
 if item in active:raise ValueError('cycle: '+item)
 if item in seen:return
 active.add(item)
 for dep in edges[item]:visit(dep)
 active.remove(item);seen.add(item)
for item in items:visit(item)
routing=task_contract.compile_batch_routing(r)
out={'existing_selections':records,'future_sources':missing,'unresolved_entries':unresolved,'errors':errors,'dependencies':edges,'routing_digest':routing['routing_digest'],'items':len(items),'batches':len(routing['batches']),'snapshot':plan_readiness.design_snapshot(r),'P5.7_frontier':plan_recovery.inspect(r,'P5.7'),'P5.5_position':positions['P5.5']}
Path('plans/2026.09.23-№1-EDUFY-FOUNDATION/artifacts/design-repair-2026-09-27-d6-input-checks.json').write_text(json.dumps(out,ensure_ascii=False,indent=2)+'\n')
print(json.dumps({'existing_selected':len(records),'future_records':len(missing),'errors':errors,'unresolved_entries':unresolved,'batches':len(routing['batches']),'items':len(items),'P5.5_deps':edges['P5.5'],'P5.7':out['P5.7_frontier'],'fingerprint':out['snapshot']['fingerprint']},ensure_ascii=False,indent=2))

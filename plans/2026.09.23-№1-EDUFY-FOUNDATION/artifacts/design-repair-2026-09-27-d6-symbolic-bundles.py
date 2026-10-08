from pathlib import Path
import json,tempfile,shutil,hashlib
from task import plan_downstream,plan_recovery,plan_bundle,plan_weight,token_estimate,plan_item_state
r=Path('plans/2026.09.23-№1-EDUFY-FOUNDATION').resolve();repo=r.parent.parent
checks=json.loads(Path('plans/2026.09.23-№1-EDUFY-FOUNDATION/artifacts/design-repair-2026-09-27-d6-input-checks.json').read_text())
items=plan_downstream._all_items(r);positions=plan_recovery._positions(r)
result={'kind':'isolated-symbolic-future-input-resolution','limitation':'Temporary non-executable placeholders only test declared paths/selectors/hash inclusion. They are not producer evidence, GREEN, readiness or execution admission. No workspace outputs fabricated.','bundles':[]}
with tempfile.TemporaryDirectory(prefix='edufy-d6-symbolic-') as tmp:
 tr=Path(tmp);pr=tr/'plans'/r.name
 # Copy plan authoring and source inputs into an isolated repo-layout fixture.
 shutil.copytree(r,pr,ignore=shutil.ignore_patterns('*.tar.gz','*.log'))
 for item,fields in items.items():
  if positions.get(item,{}).get('result') in {'closed-green','closed-deviations'}:continue
  for field in ('Inputs','Required Reads'):
   for raw in plan_bundle._raw_entries(fields.get(field,''),field):
    for token,declared in plan_weight.path_candidates(raw):
     if not declared:continue
     source=plan_weight.resolve_candidate(token,(r,repo))
     if source:
      target=tr/source.relative_to(repo)
      if not target.is_file():target.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(source,target)
     else:
      owner=[x for x in checks['future_sources'] if x['token']==token]
      assert owner and owner[0]['producers'],token
      target=(pr/token if token.startswith(('findings/','artifacts/','phases/')) else tr/token)
      target.parent.mkdir(parents=True,exist_ok=True)
      target.write_text('# 1 SYMBOLIC FUTURE OUTPUT — not evidence, not GREEN\n'+token+'\n')
 for item in items:
  if positions.get(item,{}).get('result') in {'closed-green','closed-deviations'}:continue
  bundle=plan_bundle.model(pr,item)
  entry_paths={x['path'] for x in bundle['entries']}
  if item=='P5.5':
   reports=['findings/P5-privacy-review.md','findings/P5-academic-archive.md','findings/P5-canonical-identity.md','findings/P5-author-payout.md']
   assert set(reports)<=entry_paths
   report_digests={x['path']:x['sha256'] for x in bundle['entries'] if x['path'] in reports}
   assert len(report_digests)==4
   result['P5.5_required_report_digests_in_fixture']=report_digests
  plan_item_state.build_states(pr,item_id=item,materialize_successor=False)
  plan_bundle.build(pr,item)
  result['bundles'].append({'item':item,'entries':len(bundle['entries']),'declaration_sha256':bundle['declaration']['sha256'],'paths':sorted(entry_paths),'model_validation':'pass'})
 measured=plan_weight.measure_plan(pr,plan_weight.Measurer())
 result['read_budget_existing_lower_bounds']=[{'item':x['item_id'],'weight_tokens':x['weight_tokens'],'files':x['files'],'oversized_inputs':[g for g in x['gaps'] if g['kind']=='oversized_file'],'limitation':'future placeholders have no actual producer report size'} for x in measured['items'] if x['item_id'] in {b['item'] for b in result['bundles']}]
Path('plans/2026.09.23-№1-EDUFY-FOUNDATION/artifacts/design-repair-2026-09-27-d6-symbolic-bundles.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n')
print(json.dumps({'isolated_bundle_models':len(result['bundles']),'all_models_validate':True,'P5.5_required_reports':len(result['P5.5_required_report_digests_in_fixture']),'limitation':result['limitation']},ensure_ascii=False))

from pathlib import Path
import copy,json,tempfile,sys,subprocess
from unittest.mock import patch
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent
sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import source_coverage_api,canonical,digest
c=source_coverage_api();scratch=ROOT/'storage/hybrid/literal-callback-review';scratch.mkdir(parents=True,exist_ok=True);c.SCRATCH_ROOT=scratch
receipts=[]
def classify(cov,sym):
 cov=copy.deepcopy(cov);edges={};companions={v['string_site_id'] for v in sym['callbacks'].values() if v['disposition']=='literal_function_lookup' and v['string_site_id']}
 for key,site in cov['sites'].items():
  kind=site['token_kind']
  if kind in c.NONLOADING:
   cov['classifications'][key]={'load_stage':'declaration','resolution':'nonloading','nonloading_reason':c.NONLOADING[kind]};continue
  lookup=sym['lookups'].get(key,{});stage='declaration' if kind.startswith('declaration_') else 'active_resolution';target=lookup['selected'] if key in companions else site['resolved_target'];resolution='source' if lookup.get('status') in {'same_file_function','same_file_prior_const'} else 'internal'
  cov['classifications'][key]={'load_stage':stage,'resolution':resolution,'edge_id':key};edges[key]={'source':{'path':site['path'],'sha256':cov['php_files'][site['path']]['sha256']},'target':target,'load_stage':stage}
 return cov,edges
def gate(root,cov,edges):
 composition={'profiles':{'fixture':{'processes':{'http':{'records':[],'aliases':{}}}}},'records':{}}
 return c.verify_staged_gate(root,cov,edges,composition,'fixture',{'classmap':{}},{},php='target',scratch=scratch)
def reject(id,fn):
 try:fn()
 except (ValueError,KeyError,json.JSONDecodeError) as e:receipts.append({'id':id,'status':'rejected','reason':str(e)});return
 raise AssertionError('Accepted negative '+id)
with tempfile.TemporaryDirectory(prefix='fixtures-',dir=scratch) as t:
 root=Path(t)
 cases=[
 ('native_alias_companion',r"<?php namespace Review; use function call_user_func_array as invoke; invoke('\StRlEn',['x']);",True),
 ('same_file_qualified_forward',r"<?php namespace Review; \call_user_func('Review\target'); function target(){}",True),
 ('global_literal_ignores_local_function',r"<?php namespace Review; function target(){} call_user_func('target');",False),
 ('conditional_dispatcher_shadow',r"<?php namespace Review; if(false){function call_user_func(){}} call_user_func('strlen','x');",False),
 ('dynamic_native_dispatcher_producer',r"<?php ('call_user_func')('strlen','x');",False),
 ('nested_define_producer',r"<?php call_user_func_array('\DeFiNe',['X',1]);",False),
 ('named_second_argument',r"<?php call_user_func('strlen',string:'x');",False),
 ('included_function_unavailable',r"<?php include __DIR__.'/other.php'; call_user_func('target');",False),
 ]
 for id,source,positive in cases:
  for p in root.glob('*.php'):p.unlink()
  (root/'calls.php').write_text(source)
  if id=='included_function_unavailable':(root/'other.php').write_text('<?php function target(){}')
  cov,sym=c._analysis(root,php='target',scratch=scratch);assert all(digest(canonical(site))==key for key,site in cov['sites'].items());classified,edges=classify(cov,sym)
  if positive:
   result=gate(root,classified,edges);assert result['status']=='staged_source_verified';receipts.append({'id':id,'status':'positive_exact_gate','callbacks':sym['callbacks']})
   if id=='native_alias_companion':
    companion=next(v['string_site_id'] for v in sym['callbacks'].values());bad=copy.deepcopy(edges);bad[companion]['target']='trim';reject('companion_foreign_function_target',lambda:gate(root,classified,bad))
    native=c.internal_symbols(php='target',scratch=scratch);native['functions'].append('invented_callback');reject('fresh_native_forgery',lambda:c.verify_coverage(root,classified,edges,{},native,php='target',scratch=scratch))
  else:reject(id,lambda:gate(root,classified,edges))
 # Actual UTF8 output exceeds typical log chunk boundaries; exact source bytes replay.
 for p in root.glob('*.php'):p.unlink()
 literal='뷰'*120000+'\\tail';(root/'calls.php').write_text("<?php '"+literal+"'; call_user_func('strlen','x');")
 cov,sym=c._analysis(root,php='target',scratch=scratch);again,repeated=c._analysis(root,php='target',scratch=scratch);assert cov==again and sym==repeated
 assert next(s['resolved_target'] for s in cov['sites'].values() if s['token_kind']=='string_target')==literal
 assert all(digest(canonical(site))==key for key,site in cov['sites'].items());receipts.append({'id':'large_utf8_actual_target_replay','status':'pass','literal_utf8_bytes':len(literal.encode()),'site_digest':digest(canonical(cov['sites']))})
 # Modify trusted invocation RESULTS only, never proof-select a different executable.
 real=c.target_php
 for mutation in ['hash','boolean_length','symlink','exit']:
  def modified(command,output,*a,**kw):
   r=real(command,output,*a,**kw)
   if command[0]=='-r':
    assert command[-1]==str(c.SCANNER) and command[-3]==str(Path(output)/'request.json') and command[-2]==str(Path(output)/'result.json')
    receipt=json.loads(r.stdout)
    if mutation=='hash':receipt['sha256']='0'*64
    elif mutation=='boolean_length':receipt['bytes']=True
    elif mutation=='exit':r.returncode=1
    else:
     p=Path(command[-2]);p.rename(p.with_name('alternate.json'));p.symlink_to('alternate.json')
    r.stdout=json.dumps(receipt)
   return r
  with patch.object(c,'target_php',side_effect=modified):reject('capture_'+mutation,lambda:c._analysis(root,php='target',scratch=scratch))
(OUT/'target-adversarial.json').write_text(json.dumps({'status':'independent_target_review_pass','source_execution':'parser only; no product bootstrap/DB','cases':receipts,'tool_hashes':{p:digest((ROOT/'scripts/hybrid'/p).read_bytes()) for p in ['source-scan.php','source-symbols.php','source-coverage.py','test-literal-callbacks.py']},'fixed_tool_hashes':{str(p.relative_to(ROOT)):digest(p.read_bytes()) for p in [c.RUNNER,c.INTERNAL_COLLECTOR,ROOT/'scripts/hybrid/artifacts.py',ROOT/'docker/compose.hybrid-tooling.yaml']}},ensure_ascii=False,indent=2)+'\n')
print(json.dumps({'independent_cases':len(receipts),'status':'pass'}))

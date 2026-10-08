from pathlib import Path
import sys,json,copy,tempfile
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent;sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import source_coverage_api
c=source_coverage_api();scratch=ROOT/'storage/hybrid/source-symbol-review';scratch.mkdir(parents=True,exist_ok=True);receipts=[]
for name,php_source,negative in [
 ('native_inventory_forgery','<?php strlen("x");', 'native'),
 ('goto_const_unavailable','<?php goto use_it; const TOKEN=1; use_it: var_dump(TOKEN);','source'),
 ('conditional_namespace_shadow','<?php namespace Review; if(false){ function strlen($x){return 99;} } strlen("x");','source'),
 ('same_file_forward_function','<?php namespace Review; upper("x"); function upper($x){ return $x; }',None),
 ('constant_case_exact','<?php namespace Review; const TOKEN=1; var_dump(TOKEN);',None),
]:
 with tempfile.TemporaryDirectory(prefix='case-',dir=scratch) as directory:
  root=Path(directory);(root/'fixture.php').write_text(php_source);cov,symbols=c._analysis(root,php='target',scratch=scratch);native=c.internal_symbols(php='target',scratch=scratch);edges={};classification={}
  for site_id,site in cov['sites'].items():
   kind=site['token_kind'];stage='declaration'if kind.startswith('declaration_')else'active_resolution'
   if kind in c.NONLOADING:classification[site_id]={'load_stage':stage,'resolution':'nonloading','nonloading_reason':c.NONLOADING[kind]};continue
   status=symbols['lookups'].get(site_id,{}).get('status');resolution='source'if status in{'same_file_function','same_file_prior_const'}else'internal'
   if negative=='source'and status!='native':resolution='source'
   classification[site_id]={'load_stage':stage,'resolution':resolution,'edge_id':site_id};edges[site_id]={'source':{'path':site['path'],'sha256':cov['php_files'][site['path']]['sha256']},'target':site['resolved_target'],'load_stage':stage}
  cov['classifications']=classification
  if negative=='native':native['classes'].append('Forged\\ForeignClass')
  try:
   result=c.verify_coverage(root,cov,edges,{},native,php='target',scratch=scratch);accepted=True;message=result['status']
  except ValueError as error:accepted=False;message=str(error)
  lookups=list(symbols['lookups'].values());receipts.append({'case':name,'source':php_source,'accepted':accepted,'expected_acceptance':negative is None,'matches':accepted==(negative is None),'outcome':message,'lookups':lookups})
(OUT/'target-adversarial-results.json').write_text(json.dumps({'status':'PASS'if all(r['matches']for r in receipts)else'FAIL','scope':'independent target source symbol/native availability challenge','cases':receipts},indent=2)+'\n');print(json.dumps({'cases':len(receipts),'passed':sum(r['matches']for r in receipts)}));raise SystemExit(0 if all(r['matches']for r in receipts)else 1)

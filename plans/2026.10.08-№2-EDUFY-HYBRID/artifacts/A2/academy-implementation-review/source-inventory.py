from pathlib import Path
import sys,json,hashlib,subprocess
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent;STAGE=ROOT/'storage/hybrid/academy-implementation-review/probe-tree';SCRATCH=ROOT/'storage/hybrid/academy-implementation-review/source-analysis'
sys.path.insert(0,str(ROOT/'scripts/hybrid'))
import importlib.util
spec=importlib.util.spec_from_file_location('academy_source_coverage',ROOT/'scripts/hybrid/source-coverage.py');module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
analysis=module._analysis(STAGE,php='target',scratch=SCRATCH)
coverage,symbols=analysis
raw=SCRATCH/'raw-ast.pending.json';raw.write_text(json.dumps(coverage,sort_keys=True,separators=(',',':'))+'\n')
inventory={'status':'full_staged_php_inventory_raw_AST_only_NOT_source_acceptance','scanner':coverage['scanner'],'php_files':coverage['php_files'],'sites':len(coverage['sites']),'zero_site_files':[p for p,m in coverage['php_files'].items() if not m['site_ids']],'parse_error_files':[p for p,m in coverage['php_files'].items() if m['parse_status']!='parsed'],'raw_ast_path':str(raw.relative_to(ROOT)),'raw_ast_sha256':hashlib.sha256(raw.read_bytes()).hexdigest(),'classification_status':'pending','excluded_test_inputs':{str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in (ROOT/'Modules/Clubs/tests').rglob('*.php')},'source_inventory':{str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in (ROOT/'Modules/Clubs').rglob('*.php')},'owner_source_gate_accepted':False,'whole_A2_accepted':False}
(OUT/'source-inventory.json').write_text(json.dumps(inventory,indent=2)+'\n')
print(json.dumps({'php_files':len(coverage['php_files']),'sites':len(coverage['sites']),'zero_site_files':len(inventory['zero_site_files']),'parse_errors':len(inventory['parse_error_files']),'source_accepted':False}))

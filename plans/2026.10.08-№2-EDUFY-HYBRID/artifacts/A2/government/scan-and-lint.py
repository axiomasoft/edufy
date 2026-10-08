from pathlib import Path
import hashlib,json,sys
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent
sys.path.insert(0,str(ROOT/'scripts/hybrid'))
from artifacts import target_php
paths=sorted(p.relative_to(ROOT).as_posix()for p in (ROOT/'Modules/Government').rglob('*.php')if'tests'not in p.parts)
request=OUT/'current-source-scan-request.json';result_file=OUT/'current-owner-ast.pending.json'
request.write_text(json.dumps({'root':'/app','paths':paths,'mode':'scan'},indent=2)+'\n')
capture='$scanner=$argv[1];$request=$argv[2];$output=$argv[3];$argv=[$scanner,"--input",$request];ob_start();require $scanner;$bytes=ob_get_clean();if(file_put_contents($output,$bytes)!==strlen($bytes)){throw new RuntimeException("Capture write failed");}echo json_encode(["sha256"=>hash("sha256",$bytes),"bytes"=>strlen($bytes)],JSON_THROW_ON_ERROR)."\\n";'
argv=['-r',capture,'--',str(ROOT/'scripts/hybrid/source-scan.php'),str(request),str(result_file)]
result=target_php(argv,OUT)
receipt={'exit':result.returncode,'argv':argv,'stdout':result.stdout,'stderr':result.stderr,'scanner_sha256':hashlib.sha256((ROOT/'scripts/hybrid/source-scan.php').read_bytes()).hexdigest()}
if result.returncode:raise SystemExit(result.stderr or result.stdout)
meta=json.loads(result.stdout);data=result_file.read_bytes();assert len(data)==meta['bytes']and hashlib.sha256(data).hexdigest()==meta['sha256']
scan=json.loads(data);assert set(scan['php_files'])==set(paths)
assert all(v['parse_status']=='parsed'for v in scan['php_files'].values()),{k:v['parse_status']for k,v in scan['php_files'].items()}
receipt.update(status='exact_current_owner_AST_only_final_site_dispositions_pending',php_files=len(scan['php_files']),sites=len(scan['sites']),captured_bytes=meta)
(OUT/'owner-ast-receipt.json').write_text(json.dumps(receipt,indent=2)+'\n')
lint=target_php([str(OUT/'lint.php')],OUT)
(OUT/'lint-receipt.json').write_text(json.dumps({'exit':lint.returncode,'stdout':lint.stdout,'stderr':lint.stderr,'argv':[str(OUT/'lint.php')]},indent=2)+'\n')
print(json.dumps({'owner_php':receipt['php_files'],'sites':receipt['sites'],'lint_exit':lint.returncode,'lint':lint.stdout,'limits':'raw_AST_sites_not_classified_full_profile_source_gate_pending'}))
if lint.returncode:raise SystemExit(1)

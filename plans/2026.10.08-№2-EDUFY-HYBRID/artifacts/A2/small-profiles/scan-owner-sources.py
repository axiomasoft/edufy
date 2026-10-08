from pathlib import Path
import hashlib
import json
import sys

ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'scripts/hybrid'))
from artifacts import target_php

paths = sorted(
    path.relative_to(ROOT).as_posix()
    for module in ['Tutoring', 'Showcase']
    for path in (ROOT / 'Modules' / module).rglob('*.php')
    if not path.is_symlink() and 'tests' not in path.relative_to(ROOT / 'Modules' / module).parts
)
request = OUT / 'source-scan-request.json'
request.write_text(json.dumps({'root': '/app', 'paths': paths, 'mode': 'scan'}, indent=2) + '\n')
result_file = OUT / 'source-scan-result.json'
capture = (
    '$scanner=$argv[1];$request=$argv[2];$output=$argv[3];'
    '$argv=[$scanner,"--input",$request];ob_start();require $scanner;$bytes=ob_get_clean();'
    'if(file_put_contents($output,$bytes)!==strlen($bytes)){throw new RuntimeException("Scanner capture write failed");}'
    'echo json_encode(["sha256"=>hash("sha256",$bytes),"bytes"=>strlen($bytes)],JSON_THROW_ON_ERROR)."\\n";'
)
argv = ['-r', capture, '--', str(ROOT / 'scripts/hybrid/source-scan.php'), str(request), str(result_file)]
execution = target_php(argv, OUT)
if execution.returncode != 0:
    raise SystemExit(execution.stderr[-2500:] or execution.stdout[-2500:])
capture_receipt = json.loads(execution.stdout)
data = result_file.read_bytes()
if len(data) != capture_receipt['bytes'] or hashlib.sha256(data).hexdigest() != capture_receipt['sha256']:
    raise SystemExit('Captured AST scan bytes/hash mismatch')
scan = json.loads(data)
summary = {
    'status': 'raw_owner_ast_inventory_only_source_attribution_pending',
    'runtime': 'target PHP 8.5.8 / PHP-Parser 8.5 AST mode',
    'paths': paths,
    'php_file_count': len(scan['php_files']),
    'site_count': len(scan['sites']),
    'parse_statuses': {key: value['parse_status'] for key, value in scan['php_files'].items()},
    'source_scan_sha256': capture_receipt['sha256'],
    'source_scan_bytes': capture_receipt['bytes'],
    'site_dispositions': 'unclassified; no whole-source closure is claimed',
    'whole_a2_status': 'pending',
}
(OUT / 'source-inventory-receipt.json').write_text(json.dumps(summary, ensure_ascii=False, indent=2) + '\n')
print(json.dumps({key: summary[key] for key in ['status', 'php_file_count', 'site_count', 'source_scan_sha256']}))

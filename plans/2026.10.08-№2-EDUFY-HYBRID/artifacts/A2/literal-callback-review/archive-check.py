from pathlib import Path
import json,gzip,hashlib,subprocess,sys
from collections import Counter
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent;AUTHOR=OUT.parent/'literal-callbacks';sys.path.insert(0,str(ROOT/'scripts/hybrid'));from artifacts import digest,canonical,invoke_projection
summary=json.loads((AUTHOR/'candidate-counts.json').read_bytes());decoded={}
for name,meta in summary['archives'].items():
 b=(AUTHOR/meta['path']).read_bytes();assert digest(b)==meta['sha256'];raw=gzip.decompress(b);assert digest(raw)==meta['decoded_sha256'];decoded[name]=json.loads(raw)
old=decoded['baseline-unclassified-scan.json'];new=decoded['current-unclassified-scan.json'];before=decoded['baseline-source-symbols.json'];symbols=decoded['source-symbols.json']
for scan in [old,new]:assert all(digest(canonical(site))==key for key,site in scan['sites'].items())
assert set(old['sites'])<set(new['sites']);assert all(new['sites'][key]==value for key,value in old['sites'].items());added={key:site for key,site in new['sites'].items() if key not in old['sites']};assert len(added)==2 and all(site['token_kind']=='literal_function_callback' and site['resolved_target']=='array_merge' for site in added.values())
assert len(old['sites'])==141845 and len(new['sites'])==141847;assert len(new['php_files'])==5469
assert sum(s['resolved_target'] is None for s in old['sites'].values())==sum(s['resolved_target'] is None for s in new['sites'].values())==8791
assert before['functions']==symbols['functions'] and before['constants']==symbols['constants'];assert before['runtime_producers']==symbols['runtime_producers'];assert Counter(p['mechanism'] for p in symbols['runtime_producers'])=={'eval':3,'include_load':801,'runtime_callback':176}
assert len(symbols['callbacks'])==2 and all(v['disposition']=='literal_function_lookup' for v in symbols['callbacks'].values())
root=ROOT/'storage/hybrid/source-coverage/literal-callbacks/baseline-tools/candidate-learning'
for path,entry in new['php_files'].items():assert digest((root/path).read_bytes())==entry['sha256']==old['php_files'][path]['sha256']
for p in ['source-scan.php','source-symbols.php']:
 exact=subprocess.check_output(['git','show','cf9f998:scripts/hybrid/'+p]);assert (root.parent/'scripts/hybrid'/p).read_bytes()==exact
for path,h in json.loads((AUTHOR/'source-hashes.json').read_text()).items():assert digest((ROOT/path).read_bytes())==h
for path in ['scripts/hybrid/source-coverage.schema.json','tests/Architecture/Runtime/SourceCoverage/entrypoint-runner.php','tests/Architecture/Runtime/SourceCoverage/internal-symbols.php','scripts/hybrid/artifacts.py','docker/compose.hybrid-tooling.yaml']:
 assert (ROOT/path).read_bytes()==subprocess.check_output(['git','show','cf9f998:'+path])
commands={}
for name in ['callback','symbols','coverage','staged']:
 receipt=json.loads((AUTHOR/(name+'-target-final-command.json')).read_bytes());assert receipt['exit']==0;log=(AUTHOR/receipt['log']).read_bytes();assert digest(log)==receipt['log_sha256'];assert b'OK' in log and b'\nFAILED' not in log and b' skipped ' not in log;commands[name]=receipt
artifact=json.loads((root/'artifact.json').read_bytes());assert artifact['source_gate_state']=='quarantined';assert digest((root/'artifact.json').read_bytes())==summary['candidate_receipt_sha256'];assert digest((root/'composer.lock').read_bytes())==summary['projected_lock_sha256'];assert summary['actual_staged_gate']['status']=='rejected_pending'
inspection=invoke_projection('inspect',root/'artifact.json',root,None,'target');assert set(p['name'] for p in json.loads((root/'composer.lock').read_bytes())['packages'])<=set(inspection['installed_versions']);assert len(json.loads((root/'composer.lock').read_bytes())['packages'])==73
(OUT/'projection-inspect.json').write_text(json.dumps(inspection,indent=2)+'\n')
(OUT/'archive-reconciliation.json').write_text(json.dumps({'status':'independent_archives_projection_pass','php_files':5469,'sites_before':141845,'sites_after':141847,'added':added,'null_before_after':8791,'producer_records_byte_equal':True,'runtime_callback':{'auditable':2,'pending':174},'php_hashes_match_actual_candidate':True,'baseline_tool_bytes_git_exact':True,'fixed_helpers_git_unchanged':True,'candidate_quarantined':True,'full_gate_red':True,'packages':73,'final_command_logs_verified':commands},indent=2)+'\n')
print(json.dumps({'status':'pass','files':5469,'sites':141847,'only_added':2,'null':8791,'pending_callbacks':174,'packages':73}))

#!/usr/bin/env python3
"""Archive exact owned receipts and bind stable evidence hashes after finite probes."""
import ast
import hashlib
import importlib.util
import json
from pathlib import Path
import shutil
import subprocess
import sys
sys.dont_write_bytecode=True
ROOT=Path('/home/vostrikov/projects/edufy')
OUT=Path(__file__).resolve().parent
OWN=ROOT/'storage/hybrid/build-subject-provenance-correction'
def digest(data):return hashlib.sha256(data).hexdigest()
def write(path,data):path.write_text(json.dumps(data,ensure_ascii=False,sort_keys=True,separators=(',',':'))+'\n')
receipt=json.loads((OUT/'probe-receipt.json').read_bytes())
assert receipt['exit']==0 and receipt['common_applied'] is False
assert all(c['cleanup_verified'] and c['healthcheck']==['NONE'] and c['process_exit']==0 for c in receipt['target_controls'])
assert (OUT/'probes.stderr').read_bytes()==b''
assert not any((OWN/'replays').iterdir())
spec=importlib.util.spec_from_file_location('final_generator',OUT/'make-patch.py');maker=importlib.util.module_from_spec(spec);spec.loader.exec_module(maker)
original,patched=maker.proposed_source()
assert digest((OUT/'artifacts.py.proposed.v2.patch').read_bytes())==receipt['patch_sha256']
extra=json.loads((OUT/'extra-api-probes.json').read_bytes())
assert extra['exit']==0 and extra['target_calls']==0 and extra['proposed_module_sha256']==digest(patched.encode())
# Structural preservation is reported honestly; it is not an application-boot test.
old_functions={f.name:f for f in ast.parse(original).body if isinstance(f,ast.FunctionDef)}
new_functions={f.name:f for f in ast.parse(patched).body if isinstance(f,ast.FunctionDef)}
unchanged=['prepare','promote','source_coverage_api','build_projection','selected_composition','invoke_projection','target_projection','unpack_package']
for name in unchanged:assert ast.dump(old_functions[name])==ast.dump(new_functions[name]),name
old_body=old_functions['verify'].body
start=next(i for i,n in enumerate(old_body) if isinstance(n,ast.If) and isinstance(n.test,ast.BoolOp) and ast.unparse(n.test)=='not _candidate or _closure')
new_body=new_functions['verify'].body
assert [ast.dump(n) for n in old_body[start:]]==[ast.dump(n) for n in new_body[1:]]
structural={'exit':0,'method':'Python AST exact comparison ignoring location attributes','unchanged_functions':unchanged,'verify_source_closure_edge_return_tail_unchanged':True,'source_coverage_api_calls_from_factory':0,'no_candidate_inspection_in_factory':True}
write(OUT/'scoped-structural-preservation.json',structural)
# Persist raw actual target records before scratch is discarded by any later cleanup.
archive=OUT/'target-receipts';archive.mkdir(exist_ok=True)
raw_names=['compose.json','rendered-config.json','before-inspect.json','after-inspect.json','output.log','cleanup.log']
for control in receipt['target_controls']:
    invocation=ROOT/control['invocation']
    destination=archive/invocation.name;destination.mkdir(exist_ok=True)
    for name in raw_names:
        assert (invocation/name).is_file(),name
        shutil.copyfile(invocation/name,destination/name)
# Preserve initial rejected prestart lifecycle as own evidence and prove exact names are absent.
first=json.loads((OUT/'first-attempt.probe-receipt.json').read_bytes())
first_cleanup=[]
for call in first['target_commands']:
    argv=call['argv']
    if argv[:2]==['docker','compose'] and argv[-1]=='down':
        assert call['exit']==0
        project=argv[argv.index('-p')+1]
        name=project+'-tooling-1'
        absent=subprocess.run(['docker','inspect',name],capture_output=True,text=True)
        assert absent.returncode!=0
        first_cleanup.append({'argv':['docker','inspect',name],'exit':absent.returncode,'stdout':absent.stdout,'stderr':absent.stderr,'owned_compose_down_exit':0})
write(OUT/'first-attempt-owned-cleanup-readback.json',first_cleanup)
assert first_cleanup
# Reviewer's RED records are linked, not overwritten or relabelled PASS.
old_review=OUT.parent/'primary-launch-implementation-review/review-receipt.json'
red=json.loads(old_review.read_bytes())
original_cases=[case for case in red['cases'] if case['name'].startswith('REPRO held hook')]
assert len(original_cases)==2 and all(c['detail']['unexpected_acceptance'] is True for c in original_cases)
write(OUT/'original-PL-H1-readback.json',{'original_receipt':str(old_review.relative_to(ROOT)),'sha256':digest(old_review.read_bytes()),'original_held_patch_sha256':red['held_patch']['sha256'],'original_red_cases':original_cases,'remains_red':True})
for p,expected in receipt['start_hashes'].items():assert digest((ROOT/p).read_bytes())==expected
report=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/execution/A2-build-subject-provenance-correction.md'
# Exact source/code evidence and all final persisted target files. Terminal is excluded to avoid self-reference.
evidence={str(path.relative_to(ROOT)):digest(path.read_bytes()) for path in sorted(OUT.rglob('*')) if path.is_file() and path.name not in {'terminal-result.json','evidence-index.json'}}
write(OUT/'evidence-index.json',{'schema_version':1,'files':evidence})
terminal={'schema_version':1,'exit':0,'decision':'HELD_V2_READY_FOR_FRESH_INDEPENDENT_CORRECTION_RECHECK','cases':len(receipt['cases']), 'extra_no_target_API_cases':len(extra['cases']),
    'owned_target_invocations':len(receipt['target_controls']),'target_process_exits':[c['process_exit'] for c in receipt['target_controls']],
    'all_final_healthchecks_disabled':True,'all_owned_target_cleanups_verified':True,'replay_trees_removed':True,
    'common_applied':False,'common_sha256':digest((ROOT/'scripts/hybrid/artifacts.py').read_bytes()),
    'patch_sha256':receipt['patch_sha256'],'proposed_module_sha256':digest(patched.encode()),
    'probe_receipt_sha256':digest((OUT/'probe-receipt.json').read_bytes()),'report_sha256':digest(report.read_bytes()),
    'evidence_index_sha256':digest((OUT/'evidence-index.json').read_bytes()),'original_PL_H1_remains_RED':True,
    'accepted_LA_values':False,'accepted_source_positives':0,'accepted_owner_boots':0,'source_closure_calls':0,
    'zero_unadmitted_effects':True,'validation_limit':'historical candidate build provenance; no current-tree/source/native-hook/boot acceptance',
    'argv':['python3',str((OUT/'run-probes.py').relative_to(ROOT))],'shell_exit':0,'scoped_structural_check_exit':0,'extra_api_argv':['python3',str((OUT/'extra-api-probes.py').relative_to(ROOT))],'extra_api_exit':0}
write(OUT/'terminal-result.json',terminal)
print(json.dumps(terminal,indent=2))

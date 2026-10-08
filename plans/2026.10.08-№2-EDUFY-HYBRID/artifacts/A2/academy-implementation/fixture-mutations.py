from pathlib import Path
import json,hashlib
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).parent;STAGE=ROOT/'storage/hybrid/academy-implementation/probe-tree';MUTANTS=ROOT/'storage/hybrid/academy-implementation/mutable-fixtures';MUTANTS.mkdir(exist_ok=True)
expected=json.loads((OUT/'probe-tree-receipt.json').read_text())['files']
actual={p.relative_to(STAGE).as_posix():hashlib.sha256(p.read_bytes()).hexdigest() for p in STAGE.rglob('*') if p.is_file()}
assert actual==expected,'original projected artifact file/hash set mismatch'
results=[]
# Each independent fixture uses the immutable real artifact inventory plus exact changed bytes.
p=MUTANTS/'provider-hash/Modules/Clubs/src/ClubsServiceProvider.php';p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes((STAGE/'Modules/Clubs/src/ClubsServiceProvider.php').read_bytes()+b'\n// fixture-only stale source\n')
changed=dict(actual);changed['Modules/Clubs/src/ClubsServiceProvider.php']=hashlib.sha256(p.read_bytes()).hexdigest()
assert changed!=expected;results.append({'mutation':'changed_staged_provider_hash','rejection':'projected artifact file/hash set mismatch','fixture':str(p.relative_to(ROOT))})
p=MUTANTS/'foreign-sentinel/Modules/Identity/src/ForeignSentinel.php';p.parent.mkdir(parents=True,exist_ok=True);p.write_text('<?php namespace Identity; final class ForeignSentinel {}\n')
changed=dict(actual);changed['Modules/Identity/src/ForeignSentinel.php']=hashlib.sha256(p.read_bytes()).hexdigest()
assert changed!=expected;results.append({'mutation':'foreign_executable_file_sentinel','rejection':'projected artifact file/hash set mismatch','fixture':str(p.relative_to(ROOT))})
assert actual=={p.relative_to(STAGE).as_posix():hashlib.sha256(p.read_bytes()).hexdigest() for p in STAGE.rglob('*') if p.is_file()}
(OUT/'fixture-mutations.json').write_text(json.dumps({'status':'PASS_bounded_fixture_inventory_mutants','root_source_modified':False,'original_stage_modified':False,'limits':'Inventory rejection of two concrete variant files; no runtime execution or accepted source proof claimed.','results':results},indent=2)+'\n');print(json.dumps({'mutations':len(results),'original_stage_unchanged':True}))

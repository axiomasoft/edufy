#!/usr/bin/env python3
"""Bounded correction consistency checks; not independent review acceptance."""
import hashlib
import json
from pathlib import Path
import subprocess

ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
PLAN = OUT.parents[2]
detail = PLAN/'execution/A2-academy-detail.md'
def sha(path): return hashlib.sha256(path.read_bytes()).hexdigest()
def read(name): return json.loads((OUT/name).read_text())
preserved=read('preserved-input-hashes.json')
for path,digest in preserved.items(): assert sha(ROOT/path)==digest,path
source=read('prospective-source-audit.json')
assert len(source['paths'])==33 and source['source_grant'] is False
ctor_count=sum(bool(x['constructor']) and x['sha256'] is not None for x in source['paths'])
assert ctor_count==18
migrations=read('migration-body-policy.json')
assert (migrations['direct_bodies'],migrations['pending_direct_bodies'],migrations['local_direct_bodies'])==(18,14,4)
audience=read('audience-branch-policy.json')
assert len(audience['branches'])==9 and sum(x['review_authority_before_first_query'] for x in audience['branches'])==4
approved=next(x for x in audience['branches'] if x['status']=='approved')
assert approved['review_authority_before_first_query'] is True
callback=read('callback-case-ledger.json')
assert len(callback['callbacks'])==63 and len(callback['factories'])==3
assert not any(x['executed_in_correction'] for x in callback['callbacks']+callback['factories'])
target=read('optional-target-receipt.json')
assert target['exit_code']==0 and target['cases']==12 and target['runner_sha256']==sha(OUT/'optional-probe.php')
assert (OUT/'optional-target.stderr').read_text()==''
artifact_manifest=json.loads((ROOT/'architecture/manifests/artifacts.json').read_text())
pending={k:v['source_edges_status'] for k,v in artifact_manifest['profiles'].items()}
assert len(pending)==15 and set(pending.values())=={'pending'}
status=json.loads((PLAN/'status.json').read_text())
assert status['slices']['A2']=='in_progress'
assert subprocess.check_output(['git','diff','--name-only','--','Modules/Clubs'],cwd=ROOT,text=True)==''
concurrent_production_paths=subprocess.check_output(['git','diff','--name-only','--','Modules','app','packages','architecture','composer.json','composer.lock'],cwd=ROOT,text=True).splitlines()
text=detail.read_text()
assert 'six migration up/down' not in text and 'six migration units' not in text
assert text.count('## Material correction AC-D1–D3')==1
for x in source['paths']: assert x['path'].removeprefix('Modules/Clubs/') in text
for x in migrations['migrations']: assert Path(x['path']).name in text
hashes={str(p.relative_to(ROOT)):sha(p) for p in sorted(OUT.rglob('*'))
        if p.is_file() and p.name!='correction-checks.json'}
result={'status':'PASS_detail_consistency_only_independent_re_review_required','detail_sha256':sha(detail),
    'checks':{'preserved_input_files':len(preserved),'prospective_paths':33,'lazy_constructor_targets':18,
              'migration_bodies':18,'pending_bodies':14,'local_bodies':4,'valid_audience_pairs':9,
              'pending_audience_pairs':4,'callback_ids':63,'factories':3,'target_parameter_shape_cases':12,
              'Clubs_source_diff_empty':True,'concurrent_root_production_paths':concurrent_production_paths,
              'all_15_source_statuses_pending':True,'A2':'in_progress'},
    'artifact_hashes':hashes,'source_grant':False,'independent_review_pass':False,
    'limitations':['No production implementation or actual class rewrite','Parameter prototypes only; no provider boot',
                   'No final Composer projection/AST closure/business DB test','Root schema/event/export/source dependencies held']}
(OUT/'correction-checks.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n')
print(json.dumps({k:v for k,v in result.items() if k!='artifact_hashes'},ensure_ascii=False,indent=2))

from pathlib import Path
import hashlib,json
R=Path('/home/vostrikov/projects/edufy');O=Path(__file__).resolve().parent;S=R/'storage/hybrid/contextual-di-runtime-correctness-fix';F=S/'fixture';P=O.parents[2]
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
lease=json.loads((P/'execution/A2-contextual-di-runtime-correctness-source-lease.json').read_text());source={}
for path in lease['paths']:
 assert sha(R/path)==sha(F/path),path
 assert sha(O/'original'/path)==lease['paths'][path]
 source[path]=sha(R/path)
original=json.loads((O.parent/'contextual-di-runtime-implementation/final-readonly.stdout').read_text())
current=json.loads((O/'freeze-generation.stdout').read_text())
assert set(original['cases'])<=set(current['cases']) and len(original['cases'])==76
assert current['case_count']==116 and set(current['cases'].values())=={'PASS'} and current['php']=='8.5.8'
for p in (R/'app/Runtime').glob('*.php'):assert sha(p)==sha(F/'app/Runtime'/p.name)
assert sha(R/'bootstrap/runtime.php')==sha(F/'bootstrap/runtime.php')
assert sha(R/'Modules/Files/tests/a2-composition.php')=='ef81a3aad64bdefb8f27cfb9298815e46972eaf411110902298e497b2f595591'
assert sha(R/'scripts/hybrid/artifacts.py')=='50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431'
immutable={p.relative_to(S).as_posix():sha(p) for p in F.rglob('*') if p.is_file()}
(O/'prepared-inputs.json').write_text(json.dumps({'source_hashes':source,'immutable_fixture_inventory':immutable,'original76_retained':True,'original_files97_fixture_not_rerun':True,'fixture_only':True},indent=2)+'\n')
print(json.dumps({'source':source,'original76_retained':True,'immutable_files':len(immutable)}))

from pathlib import Path
import hashlib,json,subprocess,sys
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).resolve().parent
hashfile=lambda p: hashlib.sha256(p.read_bytes()).hexdigest()
stage=ROOT/'storage/hybrid/small-profiles/probe-tree'
receipt=json.loads((OUT/'probe-tree-receipt.json').read_text())
assert all(hashfile(stage/path)==digest for path,digest in receipt['files'].items())
assert not any((stage/'Modules'/name).exists() for name in ['Identity','SchoolOrg','Platform','Government','Social','Notifications'])
inputs={};sourcechecks=[];a1=json.loads((ROOT/'architecture/manifests/registrations.json').read_text())
registrations={entry['id']:entry for entry in a1['registrations']}
for name in ['learning','public','admin']:
    path=ROOT/'architecture/composition'/f'{name}.json';inputs[str(path.relative_to(ROOT))]=hashfile(path)
    fragment=json.loads(path.read_text())
    assert 'scheduler' not in {role for record in fragment['records'] for role in record['processes']}
    for record in fragment['records']:
        source=record['source'];path=ROOT/source['path'];assert hashfile(path)==source['sha256']
        assert all(registrations[id]['owner_service']==name for id in record['a1_ids'])
        sourcechecks.append({'record':record['id'],'source':source,'a1_ids':record['a1_ids']})
public=json.loads((ROOT/'architecture/composition/public.json').read_text());byid={r['id']:r for r in public['records']}
assert 'registration-f21eff71161680254a17' in byid['public.fsm.enrollment_register_creation']['a1_ids']
assert 'registration-f21eff71161680254a17' not in byid['public.fsm.enrollment_request_creation']['a1_ids']
assert all(v['available'] is False for v in public['capabilities'].values())
currentContracts=json.loads((ROOT/'architecture/manifests/contracts.json').read_text());contractchecks=[]
for record in currentContracts['contracts']:
    if {'learning','public','admin'} & set(record['consumers']):
        relative=record['source']['path'];assert hashfile(ROOT/relative)==record['source']['sha256'];assert hashfile(stage/relative)==record['source']['sha256'];contractchecks.append(record)
kernel=json.loads((ROOT/'architecture/manifests/kernel.json').read_text())
for record in kernel['files']:
    relative=record.get('destination') or record['source']['path'];assert hashfile(ROOT/relative)==hashfile(stage/relative)
owner_php={}
for name in ['Tutoring','Showcase']:
    for path in (ROOT/'Modules'/name).rglob('*.php'):
        if 'tests' in path.relative_to(ROOT/'Modules'/name).parts:continue
        relative=path.relative_to(ROOT).as_posix();assert hashfile(path)==hashfile(stage/relative);owner_php[relative]=hashfile(path)
for group in ['app/Runtime','bootstrap']:
    for path in (stage/group).rglob('*'):
        if path.is_file(): assert hashfile(path)==hashfile(ROOT/path.relative_to(stage))
sourceStates=json.loads((ROOT/'architecture/manifests/composition.json').read_text())['source_edges_status'];assert len(sourceStates)==15 and set(sourceStates.values())=={'pending'}
for rel in ['architecture/manifests/contracts.json','architecture/manifests/kernel.json','architecture/manifests/composition.json','architecture/manifests/capabilities.json','scripts/hybrid/artifacts.py','docker/compose.hybrid-tooling.yaml','composer.lock']:
    inputs[rel]=hashfile(ROOT/rel)
checks=[]
commands=[['python3','scripts/hybrid/catalog.py','check'],['python3','scripts/hybrid/composition.py','--allow-pending'],['git','diff','--check','--','Modules/Tutoring','Modules/Showcase','architecture/composition/learning.json','architecture/composition/public.json','architecture/composition/admin.json']]
for args in commands:
    result=subprocess.run(args,cwd=ROOT,text=True,capture_output=True);checks.append({'argv':args,'exit':result.returncode,'stdout':result.stdout,'stderr':result.stderr});assert result.returncode==0
result={'status':'current_source_hashes_a1_mapping_bounded_match_source_gate_pending','inputs':inputs,'owner_php':owner_php,'fragment_records':sourcechecks,'current_exact_contracts':contractchecks,'all15_source_statuses':sourceStates,'checks':checks,'fixture_sha256':{name:hashfile(OUT/name) for name in ['probe.php','callbacks.php','run-independent.py']},'stage_files':len(receipt['files'])}
(OUT/'current-inputs-and-checks.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n');print(json.dumps({'records':len(sourcechecks),'owner_php':len(owner_php),'contracts':len(contractchecks),'checks':[x['exit'] for x in checks]}))

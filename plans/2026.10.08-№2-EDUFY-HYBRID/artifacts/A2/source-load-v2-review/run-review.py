#!/usr/bin/env python3
"""Review-only replay. No accepted flags or source-load scanner implementation."""
import sys, json, hashlib, subprocess
from pathlib import Path
ROOT=Path(__file__).resolve().parents[5]
sys.path.insert(0,str(ROOT/'scripts/hybrid'))
from artifacts import target_php, canonical, digest, document, committed
BASE=Path(__file__).resolve().parent
SCRATCH=ROOT/'storage/hybrid/source-load-v2-review'
OLD=BASE.parent/'source-load-order'
OLD_REVIEW=BASE.parent/'source-load-detail-review'
assert Path.cwd()==ROOT
head=subprocess.check_output(['git','rev-parse','HEAD'],text=True).strip()
prototype=BASE/'collector-prototype.php'
def fingerprint(value):
    state=dict(value); state.pop('included_files',None)
    state['wrappers']=sorted(state['wrappers']);state['extensions']=sorted(state['extensions'])
    return digest(canonical(state))
checks=[]
def invoke(name,argv,expected_exit=0):
    writable=SCRATCH/name;writable.mkdir(parents=True,exist_ok=True)
    result=target_php(argv,writable)
    record={'case':name,'php_argv':argv,'compose_argv':result.args,
      'exit':result.returncode,'stdout':result.stdout,'stderr':result.stderr,
      'stdout_sha256':digest(result.stdout.encode()),'stderr_sha256':digest(result.stderr.encode())}
    checks.append(record)
    assert result.returncode==expected_exit,(name,result.returncode,result.stderr)
    if expected_exit==0: record['value']=json.loads(result.stdout)
    print(name,result.returncode,flush=True)
    return record
# Existing historical v2 semantics repeated with their exact PHP argv.
historical=json.loads((OLD/'startup-target-semantics-v2.json').read_text())
for index,prior in enumerate(historical['checks']):
    record=invoke('historical-'+str(index),prior['php_argv'])
    state=record['value']['initial_state']
    record['initial_fingerprint']=fingerprint(state)
    assert record['initial_fingerprint']==prior['experimental_premise_checks']['canonical_initial_fingerprint']
    if index==2:
        value=record['value'];assert not value['compile_function_exists']
        assert value['disk_hash_before']==value['disk_hash_after']
        assert sorted(value['initial_state']['wrappers'])==sorted(value['wrappers_after_replace'])
        assert fingerprint(value['mutated_state'])!=historical['reviewed_initial_type_fingerprint']
invoke('original-wrapper-counterexample',[str(OLD_REVIEW/'wrapper-challenge.php')],255)
# Tiny complete-response prototype, executed as a primary script with no arguments.
record=invoke('prototype-default',[str(prototype)])
baseline=record['value']; baseline_fingerprint=fingerprint(baseline)
assert set(baseline)=={'schema_version','php_version','sapi','ini','included_files','user_functions','user_classes','autoloaders','wrappers','extensions','composer_files_guard'}
assert baseline['included_files']==['/app/'+str(prototype.relative_to(ROOT))]
assert baseline['schema_version']==1 and baseline['php_version']=='8.5.8' and baseline['sapi']=='cli'
assert baseline['user_functions']==[] and baseline['user_classes']==[] and baseline['autoloaders']==0
assert baseline['composer_files_guard']=={'present':False,'type':None}
assert fingerprint({k:v for k,v in baseline.items() if k!='schema_version'})==historical['reviewed_initial_type_fingerprint']
unsafe=[
 ('prototype-harmless-prepend',['-d','auto_prepend_file='+str(OLD/'fixtures/startup-prepend.php'),str(prototype)]),
 ('prototype-preseed',['-d','auto_prepend_file='+str(OLD/'fixtures/startup-preseed.php'),str(prototype)]),
 ('prototype-wrapper-prepend',['-d','auto_prepend_file='+str(BASE/'prepend-wrapper.php'),str(prototype)]),
 ('prototype-autoloader',['-d','auto_prepend_file='+str(BASE/'prepend-autoload.php'),str(prototype)]),
 ('prototype-user-symbol',['-d','auto_prepend_file='+str(BASE/'prepend-symbol.php'),str(prototype)]),
 ('prototype-opcache',['-d','opcache.enable_cli=1',str(prototype)]),
 ('prototype-append',['-d','auto_append_file='+str(OLD/'fixtures/startup-prepend.php'),str(prototype)]),
 ('prototype-disabled-functions',['-d','disable_functions=exec',str(prototype)]),
]
for name,argv in unsafe:
    record=invoke(name,argv);record['canonical_response_fingerprint']=fingerprint(record['value'])
    record['differs_from_reviewed_default']=record['canonical_response_fingerprint']!=baseline_fingerprint
    assert record['differs_from_reviewed_default']
# Primary provenance feasibility: exact real immutable Git APIs, no candidate creation.
profiles=document(head,'profiles');manifest=document(head,'artifacts')
source_checks={}
for runtime in ['learning','files','school','government']:
    spec=manifest['profiles'][runtime];profile=next(p for p in profiles['profiles'] if p['id']==runtime)
    matches=[s for s in spec['source_files'] if s['path']=='public/index.php'];assert len(matches)==1
    entry=matches[0];assert entry['kind']=='bootstrap' and entry['owner']=='kernel'
    assert digest(committed(head,entry['path']))==entry['sha256']
    assert digest((ROOT/entry['path']).read_bytes())==entry['sha256']
    assert 'http' in profile['process_roles']
    source_checks[runtime]={'entry':entry,'source_manifest_sha256':digest(canonical(spec['source_files'])),'process_roles':profile['process_roles']}
fixed=['scripts/hybrid/artifacts.py','scripts/hybrid/source-coverage.py','scripts/hybrid/source-scan.php','scripts/hybrid/source-symbols.php',
 'scripts/hybrid/source-coverage.schema.json','docker/compose.hybrid-tooling.yaml',
 'tests/Architecture/Runtime/SourceCoverage/internal-symbols.php','tests/Architecture/Runtime/SourceCoverage/entrypoint-runner.php',
 'public/index.php','bootstrap/runtime.php','bootstrap/app.php']
source_hashes={p:digest((ROOT/p).read_bytes()) for p in fixed}
source_hashes.update({str(p.relative_to(ROOT)):digest(p.read_bytes()) for p in BASE.glob('*.php')})
payload={'status':'independent_detail_experiments_not_production_acceptance','head':head,
 'prototype_canonical_response_fingerprint':baseline_fingerprint,
 'prototype_complete_stdout_sha256':checks[8]['stdout_sha256'],
 'historical_initial_type_fingerprint':historical['reviewed_initial_type_fingerprint'],
 'checks':checks,'immutable_primary_checks':source_checks,'source_sha256':source_hashes}
(BASE/'target-replay.json').write_bytes(canonical(payload)+b'\n')
print('receipt',digest((BASE/'target-replay.json').read_bytes()),flush=True)

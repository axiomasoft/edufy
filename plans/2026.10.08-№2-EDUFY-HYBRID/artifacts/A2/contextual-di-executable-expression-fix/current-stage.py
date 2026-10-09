#!/usr/bin/env python3
"""Refresh exact final scanner witness after a comment-only source clarification."""
import importlib.util,json,shutil,subprocess,sys
from pathlib import Path
sys.dont_write_bytecode=True
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).resolve().parent;SCRATCH=ROOT/'storage/hybrid/contextual-di-executable-expression-stage-20261009-a47e';SCRATCH.mkdir(exist_ok=False)
sys.path.insert(0,str(ROOT/'scripts/hybrid'));import artifacts as a
spec=importlib.util.spec_from_file_location('final_stage_coverage',ROOT/'scripts/hybrid/source-coverage.py');c=importlib.util.module_from_spec(spec);sys.modules[spec.name]=c;spec.loader.exec_module(c);di=c.source_di
invocations=json.loads((OUT/'invocations.json').read_bytes())
def write(name,obj):(OUT/name).write_text(json.dumps(obj,indent=2,ensure_ascii=False)+'\n')
def target(command,writable_root,*args,**kwargs):
    requests=[Path(v) for v in command if isinstance(v,str) and v.endswith('/request.json') and Path(v).is_relative_to(writable_root)];kwargs['readonly_inputs']=[*kwargs.get('readonly_inputs',[]),*requests]
    r=a.target_php(command,writable_root,*args,**kwargs);invocation=Path(r.args[r.args.index('-f')+1]).parent;dest=OUT/'target-invocations'/invocation.name;shutil.copytree(invocation,dest)
    pre=json.loads((dest/'before-inspect.json').read_bytes())[0];cleanup=json.loads((dest/'cleanup.json').read_bytes());assert pre['HostConfig']['ReadonlyRootfs'] and pre['HostConfig']['NetworkMode']=='none' and not pre['HostConfig']['PortBindings'];assert not next(m['RW'] for m in pre['Mounts'] if m['Destination']=='/app');assert cleanup['absent'] and cleanup['compose_down_exit']==0
    invocations.append({'path':str(dest.relative_to(ROOT)),'php_argv':command,'exit':r.returncode,'cleanup':cleanup});write('invocations.json',invocations);return r
c.target_php=target
stage=ROOT/'storage/hybrid/contextual-di-executable-expression-author-20261009-a47c/technical-stage';fresh,_,native=c._analysis(stage,php='target',scratch=SCRATCH,_include_native=True);(OUT/'final-technical-stage-analysis.json').write_bytes(a.canonical(fresh))
assert '/di-'+a.digest((ROOT/'scripts/hybrid/source-di.php').read_bytes())+'/' in fresh['scanner']['version']
recipes=json.loads((stage/di.RECIPE_PATH).read_bytes());assert len(di.validate_recipes(recipes,fresh)['recipes'])==18
for bridge in fresh['di']['guard_bridges'].values():
    if bridge['callee']['symbol'].lower().endswith('::call'):di._verify_guards(stage,fresh['di'],bridge)
    else:assert (stage/bridge['callee']['path']).read_bytes()[slice(*bridge['callee']['byte_span'])]==b'$this->build($concrete)'
assert len(fresh['di']['guard_bridges'])==2
assert (stage/di.AUDIT_PATH).read_bytes()==di.audit_bytes(fresh['di'])
selected,_=c._canonical_selection(fresh,'community','console',root=stage);ctx=c._mint_context(stage,fresh,native,selected,'community','console')
try:di.verify_di_admission(stage,fresh,selected,recipes,_context=ctx)
except ValueError as e:
    result={'status':'RED','exception':str(e),'unchanged_registered_analysis_sha256':ctx.analysis_sha256,'scanner_version':fresh['scanner']['version']};assert 'Unresolved dynamic static DI dispatch unavailable' in str(e)
else:raise AssertionError('Final stage must remain RED')
write('final-technical-stage-result.json',result)
old=json.loads((OUT/'scans/technical-stage/analysis.json').read_bytes());assert old['di']==fresh['di'];write('final-stage-equivalence.json',{'exact_final_scanner_hash':a.digest((ROOT/'scripts/hybrid/source-di.php').read_bytes()),'old_and_final_DI_audit_identical':True})
ids=[x['cleanup']['container'] for x in invocations];r=subprocess.run(['docker','inspect',*ids],capture_output=True,text=True);write('exact-final-cleanup-absence.json',{'command':['docker','inspect',*ids],'exit':r.returncode,'stdout':r.stdout,'stderr':r.stderr,'ids':ids});assert r.returncode==1 and json.loads(r.stdout)==[] and all(cid in r.stderr for cid in ids)
check=json.loads((OUT/'check-result.json').read_bytes());check.update(target_invocations=len(invocations),owned_ids=ids,technical_stage=result);write('check-result.json',check)
assert all(a.digest((ROOT/p).read_bytes())==h for p,h in json.loads((OUT/'protected-before.json').read_bytes()).items())
print(json.dumps({'success':True,'target_invocations':len(invocations),'final_scanner_stage':'RED','all_owned_ids_absent':True}))

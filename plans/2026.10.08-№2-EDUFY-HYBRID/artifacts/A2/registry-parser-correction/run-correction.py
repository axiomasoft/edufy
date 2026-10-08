#!/usr/bin/env python3
"""Run owned copies of the 77-case author proof and 34-case independent proof."""
from pathlib import Path
import hashlib, importlib.util, json, subprocess, sys
ROOT=Path(__file__).resolve().parents[5]
HERE=Path(__file__).resolve().parent
OUT=ROOT/'storage/hybrid/registry-parser-correction'
assert Path.cwd().resolve()==ROOT
assert subprocess.check_output(['git','rev-parse','--show-toplevel'],text=True).strip()==str(ROOT)
mode=sys.argv[1]
if mode not in ('host','target'): raise ValueError(mode)
proofs=[
 ('author-proof', HERE/'parser-proof.php', OUT/'author-proof'),
 ('adversarial-proof', HERE/'adversarial-proof.php', OUT/'adversarial-proof'),
]
for _,_,dest in proofs: dest.mkdir(parents=True,exist_ok=True)
inputs=[HERE/'witness-parser.php',HERE/'parser-proof.php',HERE/'expected-rejections.json',HERE/'adversarial-proof.php',HERE/'parser-under-review.php',Path(__file__).resolve(),ROOT/'Modules/Files/src/FilesServiceProvider.php',ROOT/'Modules/Contingent/src/ContingentServiceProvider.php',ROOT/'docker/compose.hybrid-tooling.yaml',ROOT/'scripts/hybrid/artifacts.py']
receipt={'cwd':str(ROOT),'git_root':str(ROOT),'head':subprocess.check_output(['git','rev-parse','HEAD'],text=True).strip(),'mode':mode,'source_sha256':{str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in inputs},'runs':{}}
if mode=='target':
    spec=importlib.util.spec_from_file_location('registry_parser_correction_artifacts',ROOT/'scripts/hybrid/artifacts.py')
    module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
for name,script,dest in proofs:
    argv=[str(script),str(dest)]
    if mode=='host':
        actual_argv=['php']+argv
        result=subprocess.run(actual_argv,text=True,capture_output=True)
        run={'argv':actual_argv}
    else:
        control=ROOT/'storage/hybrid/a2-tooling';before=set(control.glob('invocation-*'))
        result=module.target_php(argv,dest)
        added=set(control.glob('invocation-*'))-before
        if len(added)!=1: raise RuntimeError('target-invocation-count')
        invocation=added.pop()
        run={'argv':result.args,'isolation':{'image':'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad','network_mode':'none','read_only':True,'ports':[],'bounded_writable_root':str(dest)},'cleanup':{'invocation':str(invocation.relative_to(ROOT)),'log':(invocation/'cleanup.log').read_text(),'passed':True},'compose_override':(invocation/'compose.json').read_text()}
    run.update(exit=result.returncode,stdout=result.stdout,stderr=result.stderr)
    if result.returncode!=0: raise RuntimeError(f'{name}-exit-{result.returncode}: {result.stderr}')
    payload=json.loads(result.stdout)
    run['proof']=payload
    if name=='author-proof':
        if payload.get('count')!=77 or any(v!='PASS' for v in payload.get('checks',{}).values()): raise RuntimeError('author-proof-check-failure')
        if payload.get('effects')!={'application_boot':0,'owner_construction':0,'owner_methods':0,'db':0,'product_autoload':0}: raise RuntimeError('author-proof-effects')
    else:
        cases=payload.get('cases',{})
        expected_false=[f'{kind}-{suffix}' for kind in ('retention','sql') for suffix in ('alternative-if-second-statement','alternative-elseif','alternative-foreach','alternative-while','alternative-for','alternative-switch','conditional-provider-alternative','alternative-declare-provider')]
        if len(cases)!=34 or any(not row.get('expected_met') for row in cases.values()): raise RuntimeError('adversarial-case-failure')
        for case in expected_false:
            row=cases.get(case,{})
            if row.get('actual_witness') is not False or row.get('rejection')!='unsupported-alternative-syntax': raise RuntimeError('alternative-rejection-reason:'+case)
        run['alternative_rejections']={case:cases[case]['rejection'] for case in expected_false}
        if payload.get('foreign_autoload_calls')!=0: raise RuntimeError('adversarial-autoload-effects')
    receipt['runs'][name]=run
    (HERE/(mode+'-'+name+'-receipt.json')).write_text(json.dumps({'mode':mode,'run':run,'source_sha256':receipt['source_sha256']},indent=2,ensure_ascii=False)+'\n')
(HERE/(mode+'-receipt.json')).write_text(json.dumps(receipt,indent=2,ensure_ascii=False)+'\n')
print(json.dumps({'mode':mode,'proofs':{name:{'exit':x['exit'],'checks':x['proof'].get('count',len(x['proof'].get('cases',{}))),'alternatives':x.get('alternative_rejections')} for name,x in receipt['runs'].items()}},ensure_ascii=False))

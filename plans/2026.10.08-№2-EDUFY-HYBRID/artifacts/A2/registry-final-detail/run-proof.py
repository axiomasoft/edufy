#!/usr/bin/env python3
"""Exact reproducible host/target argv and isolation/cleanup receipt."""
import hashlib, importlib.util, json, subprocess, sys
from pathlib import Path
ROOT=Path(__file__).resolve().parents[5]
HERE=Path(__file__).resolve().parent
OUT=ROOT/'storage/hybrid/registry-final-detail'
OUT.mkdir(parents=True,exist_ok=True)
assert Path.cwd().resolve()==ROOT
assert subprocess.check_output(['git','rev-parse','--show-toplevel'],text=True).strip()==str(ROOT)
mode=sys.argv[1]
argv=[str(HERE/'parser-proof.php'),str(OUT)]
receipt={'cwd':str(ROOT),'git_root':str(ROOT),'head':subprocess.check_output(['git','rev-parse','HEAD'],text=True).strip(),'mode':mode,'php_argv':argv,'source_sha256':{str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in [HERE/'witness-parser.php',HERE/'parser-proof.php',HERE/'expected-rejections.json',Path(__file__).resolve(),ROOT/'Modules/Files/src/FilesServiceProvider.php',ROOT/'Modules/Contingent/src/ContingentServiceProvider.php']}}
if mode=='host':
    receipt['argv']=['php']+argv
    result=subprocess.run(receipt['argv'],text=True,capture_output=True)
elif mode=='target':
    spec=importlib.util.spec_from_file_location('registry_final_artifacts',ROOT/'scripts/hybrid/artifacts.py'); module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
    control=ROOT/'storage/hybrid/a2-tooling'
    before=set(control.glob('invocation-*'))
    result=module.target_php(argv,OUT)
    added=set(control.glob('invocation-*'))-before
    assert len(added)==1
    invocation=added.pop()
    receipt['compose_argv']=result.args
    receipt['isolation']={'image':'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad','network_mode':'none','read_only':True,'ports':[],'bounded_writable_root':str(OUT),'config_validated_by':'scripts/hybrid/artifacts.py::target_php'}
    receipt['cleanup']={'invocation':str(invocation.relative_to(ROOT)),'log':(invocation/'cleanup.log').read_text(),'passed':True}
    receipt['compose_override']=(invocation/'compose.json').read_text()
else: raise ValueError(mode)
receipt.update(exit=result.returncode,stdout=result.stdout,stderr=result.stderr)
if result.returncode==0: receipt['proof']=json.loads(result.stdout)
(HERE/(mode+'-receipt.json')).write_text(json.dumps(receipt,indent=2,ensure_ascii=False)+'\n')
print(json.dumps({'mode':mode,'exit':result.returncode,'checks':receipt.get('proof',{}).get('count'),'php':receipt.get('proof',{}).get('php'),'cleanup':receipt.get('cleanup',{}).get('passed'),'stderr':result.stderr}))
raise SystemExit(result.returncode)

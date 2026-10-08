from pathlib import Path
import hashlib
import importlib.util
import json
import shutil
import subprocess
import sys

ROOT=Path(__file__).resolve().parents[5]
HERE=Path(__file__).resolve().parent
OUT=ROOT/'storage/hybrid/registry-final-detail-review'
label=sys.argv[2] if len(sys.argv)>2 else ''
assert label in ['', 'recheck']
if label: OUT=OUT/label
assert Path.cwd().resolve()==ROOT
assert subprocess.check_output(['git','rev-parse','--show-toplevel'],text=True).strip()==str(ROOT)
OUT.mkdir(parents=True,exist_ok=True)
source=HERE.parent/'registry-final-detail/witness-parser.php'
parser_copy=HERE/('parser-corrected-under-review.php' if label else 'parser-under-review.php')
shutil.copyfile(source,parser_copy)
mode=sys.argv[1]
argv=[str(HERE/'adversarial-proof.php'),str(OUT)]
if label: argv.append(str(parser_copy))
receipt={'mode':mode,'label':label,'php_argv':argv,'source_hashes':{str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in [source,parser_copy,HERE/'adversarial-proof.php',Path(__file__).resolve(),ROOT/'docker/compose.hybrid-tooling.yaml',ROOT/'scripts/hybrid/artifacts.py']}}
if mode=='host':
    receipt['argv']=['php']+argv
    result=subprocess.run(receipt['argv'],text=True,capture_output=True)
else:
    assert mode=='target'
    spec=importlib.util.spec_from_file_location('review_artifacts',ROOT/'scripts/hybrid/artifacts.py')
    module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
    control=ROOT/'storage/hybrid/a2-tooling';before=set(control.glob('invocation-*'))
    result=module.target_php(argv,OUT)
    added=set(control.glob('invocation-*'))-before
    assert len(added)==1
    invocation=added.pop()
    receipt['compose_argv']=result.args
    receipt['isolation']={'image':'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad','network_mode':'none','read_only':True,'ports':[],'bounded_output':str(OUT),'validated_before_start':'target_php parses resolved Compose config, checks mounts/read_only/network before up; image pinned by hashed project tooling YAML'}
    receipt['cleanup_log']=(invocation/'cleanup.log').read_text()
    receipt['compose_override']=(invocation/'compose.json').read_text()
receipt.update(exit=result.returncode,stdout=result.stdout,stderr=result.stderr)
if result.returncode==0:
    proof=json.loads(result.stdout)
    receipt['proof']=proof
    receipt['mismatches']=[name for name,item in proof['cases'].items() if not item['expected_met']]
    receipt['output_fixture_hashes']={p.name:hashlib.sha256(p.read_bytes()).hexdigest() for p in sorted(OUT.glob('*.php'))}
(HERE/((label+'-' if label else '')+mode+'-receipt.json')).write_text(json.dumps(receipt,ensure_ascii=False,indent=2)+'\n')
print(json.dumps({'mode':mode,'exit':result.returncode,'php':receipt.get('proof',{}).get('php'),'mismatches':receipt.get('mismatches'),'autoload':receipt.get('proof',{}).get('foreign_autoload_calls'),'stderr':result.stderr}))
raise SystemExit(result.returncode)

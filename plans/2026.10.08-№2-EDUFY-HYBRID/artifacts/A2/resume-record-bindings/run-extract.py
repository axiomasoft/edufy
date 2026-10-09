from pathlib import Path
import hashlib,importlib.util,json
R=Path('/home/vostrikov/projects/edufy');O=Path(__file__).resolve().parent;S=R/'storage/hybrid/a2-resume-record-bindings-20261009';S.mkdir(exist_ok=True)
helper=R/'scripts/hybrid/artifacts.py'
assert hashlib.sha256(helper.read_bytes()).hexdigest()=='98b6ab326987a19922947602c199e73e1b4c0d56ac25acc6586cdcebdfc08837'
spec=importlib.util.spec_from_file_location('record_binding_tooling',helper);m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
result=m.target_php([str(O/'extract-records.php')],S)
(O/'extract.stdout').write_text(result.stdout);(O/'extract.stderr').write_text(result.stderr)
assert result.returncode==0,result.stderr
value=json.loads(result.stdout);print(json.dumps({'proposals':len(value['proposals']),'nonliteral':len(value['blocked_nonliteral']),'recipes':value['recipe_count']}))

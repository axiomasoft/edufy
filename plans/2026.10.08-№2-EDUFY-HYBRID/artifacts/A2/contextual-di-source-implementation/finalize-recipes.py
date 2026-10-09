#!/usr/bin/env python3
"""Finalize granted actual source witnesses after runtime writer's explicit freeze."""
import hashlib, json, pathlib, pprint, subprocess
ROOT=pathlib.Path(__file__).resolve().parents[5]
OUT=pathlib.Path(__file__).resolve().parent
assert ROOT==pathlib.Path('/home/vostrikov/projects/edufy')
recipe_path=ROOT/'architecture/composition/runtime-di-bindings.json'
recipes=json.loads(recipe_path.read_text())
guard_paths=['app/Runtime/RuntimeApplication.php','app/Runtime/SourceDIAdmission.php','app/Runtime/BindingAdmission.php','app/Runtime/ContextualAdmission.php','app/Runtime/RegistrationScope.php','vendor/laravel/framework/src/Illuminate/Container/Container.php']
paths=sorted(set(guard_paths)|{row['source']['path'] for row in recipes['recipes']})
command=['php',str(ROOT/'scripts/hybrid/source-scan.php')]
result=subprocess.run(command,input=json.dumps({'root':str(ROOT),'paths':paths,'mode':'analysis'}),capture_output=True,text=True,cwd=ROOT)
(OUT/'final-witness-scan.stderr').write_text(result.stderr)
assert result.returncode==0,result.stderr
analysis=json.loads(result.stdout)
for recipe in recipes['recipes']:
    matches=[row for row in analysis['di']['registrations'].values() if row['api']==recipe['api'] and row['abstract']==recipe['abstract'] and row['enclosing_symbol']==recipe['enclosing_symbol']]
    assert len(matches)==1,(recipe['id'],matches)
    row=matches[0]
    for key in ['api','abstract','concrete_kind','concrete','enclosing_symbol','call_span','closure_witness','relay_sites']:recipe[key]=row[key]
    recipe['source']={'path':row['path'],'sha256':row['sha256']}
recipe_path.write_text(json.dumps(recipes,indent=2)+'\n')
pins={path:hashlib.sha256((ROOT/path).read_bytes()).hexdigest() for path in guard_paths}
consumer=ROOT/'scripts/hybrid/source-di.py'
text=consumer.read_text();start=text.index('_GUARD_SOURCE_HASHES = ');end=text.index('\n_CONTEXT_KEY',start)
text=text[:start]+'_GUARD_SOURCE_HASHES = '+pprint.pformat(pins,sort_dicts=True,width=110)+text[end:]
consumer.write_text(text)
(OUT/'actual-technical-analysis.json').write_text(result.stdout)
(OUT/'guard-source-pins.json').write_text(json.dumps(pins,indent=2)+'\n')
(OUT/'recipe-finalization.json').write_text(json.dumps({'command':command,'exit_code':result.returncode,'recipes':len(recipes['recipes']),'recipes_sha256':hashlib.sha256(recipe_path.read_bytes()).hexdigest(),'source_pins':pins,'scope':'actual source AST only; no product execution or release acceptance'},indent=2)+'\n')
print('Finalized exact18 recipes and actual runtime guard source pins')

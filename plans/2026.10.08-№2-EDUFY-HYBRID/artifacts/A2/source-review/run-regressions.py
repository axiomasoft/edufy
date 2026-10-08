import importlib.util, json, pathlib, subprocess, sys, unittest
root=pathlib.Path.cwd()
out=root/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/source-review'
sys.path.insert(0,str(root/'scripts/hybrid'))
spec=importlib.util.spec_from_file_location('staged_tests',root/'scripts/hybrid/test-staged-source-gate.py')
m=importlib.util.module_from_spec(spec); spec.loader.exec_module(m)
original=m.a.write_json
def owned_write(path,value):
    if pathlib.Path(path).name=='framework-mechanisms.json': path=out/'framework-mechanisms.json'
    return original(path,value)
m.a.write_json=owned_write
m.FrameworkTests.enabled=True
with (out/'staged-regressions.log').open('w') as log:
    result=unittest.TextTestRunner(stream=log,verbosity=2).run(unittest.defaultTestLoader.loadTestsFromModule(m))
print(json.dumps({'tests':result.testsRun,'failures':len(result.failures),'errors':len(result.errors),'skipped':len(result.skipped)}))
sys.exit(not result.wasSuccessful())

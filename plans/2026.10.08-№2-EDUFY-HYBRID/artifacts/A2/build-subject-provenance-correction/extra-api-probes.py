#!/usr/bin/env python3
"""No-target API rejection probes for unknown caller controls and foreign immutable objects."""
from pathlib import Path
import hashlib
import importlib.util
import json
import subprocess
import sys
from types import MappingProxyType
sys.dont_write_bytecode=True
ROOT=Path('/home/vostrikov/projects/edufy');OUT=Path(__file__).resolve().parent
assert Path.cwd()==ROOT and subprocess.check_output(['git','rev-parse','--show-toplevel'],text=True).strip()==str(ROOT)
spec=importlib.util.spec_from_file_location('api_maker',OUT/'make-patch.py');maker=importlib.util.module_from_spec(spec);spec.loader.exec_module(maker)
original,source=maker.proposed_source()
ns={'__file__':str(ROOT/'scripts/hybrid/artifacts.py'),'__name__':'extra_api_memory'};exec(compile(source,'<extra-api-memory>','exec'),ns)
target_calls=[]
def trap(*args,**kwargs):target_calls.append(True);raise AssertionError('API negatives must not launch target')
ns['target_php']=trap;ns['source_coverage_api']=trap
cases=[]
root=ROOT/'storage/hybrid/build-subject-provenance-correction/learning-cold'
for flags in [{'accepted':True},{'_candidate':False},{'_closure':True},{'inspection':{}},{'environment':{'APP_PROCESS':'unreviewed'}}]:
 try:ns['verified_build_subject'](root,**flags)
 except TypeError as error:cases.append({'caller_controls':flags,'rejected':True,'reason':str(error)})
 else:raise AssertionError('Caller control accepted')
foreign=MappingProxyType({'root':root,'data':b'{}','inventory':b'{}','classmap':b'{}','allowed_processes':b'[]','epoch':ns['_BUILD_SUBJECT_EPOCH']})
try:ns['assert_current_build_subject'](foreign)
except ValueError as error:
 assert str(error)=='Foreign or stale build subject'
 cases.append({'case':'foreign MappingProxy with real current epoch is not registered','rejected':True,'reason':str(error)})
else:raise AssertionError('Foreign object accepted')
assert not target_calls
result={'exit':0,'cases':cases,'target_calls':0,'source_closure_calls':0,'proposed_module_sha256':hashlib.sha256(source.encode()).hexdigest()}
(OUT/'extra-api-probes.json').write_text(json.dumps(result,ensure_ascii=False,sort_keys=True,separators=(',',':'))+'\n')
print('PASS',len(cases),'no-target API rejection probes')

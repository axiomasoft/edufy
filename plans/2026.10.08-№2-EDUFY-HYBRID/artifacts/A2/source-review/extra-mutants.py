import copy, importlib.util, pathlib,sys
r=pathlib.Path.cwd();sys.path.insert(0,str(r/'scripts/hybrid'));import artifacts as a
out=r/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/source-review'
spec=importlib.util.spec_from_file_location('coverage_test',r/'scripts/hybrid/test-source-coverage.py');m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
t=m.CoverageTests;t.setUpClass();c=m.coverage_api;results={}
try:
 data=copy.deepcopy(t.good);edges=copy.deepcopy(t.edges);key=next(k for k,s in data['sites'].items() if s['token_kind']=='new')
 data['classifications'][key]['load_stage']='inert_body';edges[key].update(load_stage='inert_body',seam_id='edge',operation_id='edge',admission_record_ids=['record'],proof={'path':'untrusted.php','sha256':'0'*64})
 calls=[]
 def arbitrary(*args,**kwargs):calls.append('EXECUTED');raise AssertionError('Arbitrary proof executable ran')
 try:c.verify_coverage(t.root,data,edges,t.classmap,t.internal,php='php',proof_executor=arbitrary,staged_composition={})
 except ValueError as e:results['arbitrary_executor']={'error':str(e),'calls':calls}
 assert results['arbitrary_executor']['calls']==[]
 # Exact proof/status pointers alter no real records/capabilities/edge metadata input.
 base={'profiles':{'owner':{'source_edges_status':'pending','source_edges_coverage':{'path':'a'},'source_edges':[{'source':{'sha256':'original'},'proof':{'sha256':'a'},'target':'Target','operation_id':'proof'}],'nested':{'source_edges_status':'real'}}}}
 changed=copy.deepcopy(base); changed['profiles']['owner']['nested']['source_edges_status']='CHANGED'
 assert a.build_projection('artifacts',base)!=a.build_projection('artifacts',changed)
 results['nested_metadata_preserved']=True
finally:t.tearDownClass()
a.write_json(out/'extra-mutants.json',results);print(results)

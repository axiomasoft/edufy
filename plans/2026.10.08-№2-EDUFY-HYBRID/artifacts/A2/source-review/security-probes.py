import copy, importlib.util, json, pathlib, sys
root=pathlib.Path.cwd(); sys.path.insert(0,str(root/'scripts/hybrid'))
import artifacts as a
c=a.source_coverage_api(); out=root/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/source-review'
subject=out/'internal-positive'; subject.mkdir(exist_ok=True)
(subject/'valid.php').write_bytes(b'<?php true;\n')
(subject/'vendor').mkdir(exist_ok=True); (subject/'vendor/autoload.php').write_bytes(b'<?php // zero reference generated file\n')
(subject/'vendor/composer').mkdir(exist_ok=True)
a.write_json(subject/'vendor/composer/installed.json',{'dev':False,'dev-package-names':[],'packages':[]})
a.write_json(subject/'composer.lock',{'packages':[],'packages-dev':[]})
composition={'profiles':{'owner':{'modules':['Owner'],'processes':{'http':{'records':[],'providers':[],'aliases':{}}}}},'records':{},'capabilities':{}}
coverage=c.scan(subject,php='php'); edges={}
for key,site in coverage['sites'].items():
    assert site['resolved_target']=='true'
    edge={'id':key,'runtime':'owner','source':{'path':site['path'],'sha256':coverage['php_files'][site['path']]['sha256']},'target':'true','load_stage':'active_resolution'}
    edges[key]=edge; coverage['classifications'][key]={'load_stage':'active_resolution','resolution':'internal','edge_id':key}
source_files=[{'path':'valid.php','sha256':a.digest((subject/'valid.php').read_bytes()),'kind':'owner','owner':'owner'}]
spec={'modules':['Owner'],'source_files':source_files,'source_edges':list(edges.values()),'source_edges_status':'accepted','source_edges_coverage':{'path':'runtime/source-coverage.json','sha256':a.digest(a.canonical(coverage)+b'\n')}}
a.write_json(subject/'runtime/composition.json',composition); a.write_json(subject/'runtime/source-coverage.json',coverage); a.write_json(subject/'runtime/source.json',spec)
a.write_json(subject/'runtime/packages.json',{'packages':{}}); a.write_json(subject/'runtime/contracts.json',{'contracts':[]})
inventory=a.file_inventory(subject); inventory.pop('artifact.json',None)
receipt={'schema_version':1,'source_gate_state':'accepted','runtime':'owner','files':inventory,'composition_path':'runtime/composition.json','composition_sha256':inventory['runtime/composition.json'],'process_composition_sha256':{'http':a.digest(a.canonical({'process':composition['profiles']['owner']['processes']['http'],'records':{}}))},'packages_sha256':inventory['runtime/packages.json'],'contracts_sha256':inventory['runtime/contracts.json'],'projected_lock_sha256':inventory['composer.lock'],'autoload_sha256':a.digest(a.canonical({p:h for p,h in inventory.items() if p=='vendor/autoload.php' or p.startswith('vendor/composer/')})),'config_sha256':a.digest(a.canonical({})),'source_sha256':a.digest(a.canonical(source_files))}
a.write_json(subject/'artifact.json',receipt)
inspection={'classmap':{},'builtin_classes':[],'autoload_files':[],'installed_versions':['edufy/runtime-owner'],'platform_virtuals':[]}
results={'shared_gate':c.verify_staged_gate(subject,coverage,edges,composition,'owner',inspection,{},php='php')}
orig=a.invoke_projection; a.invoke_projection=lambda *args,**kwargs:inspection
try:
    a.verify(subject,php='php'); results['artifact_verify']='PASS'
except ValueError as e: results['artifact_verify']=str(e)
finally:a.invoke_projection=orig
# Exercise exact unchanged post-gate verifier loop independently for vendor provenance.
import ast
module=ast.parse((root/'scripts/hybrid/artifacts.py').read_text()); verify=next(node for node in module.body if isinstance(node,ast.FunctionDef) and node.name=='verify')
loop=next(node for node in verify.body if isinstance(node,ast.For) and isinstance(node.target,ast.Name) and node.target.id=='edge')
block=compile(ast.Module(body=[loop],type_ignores=[]),'actual-artifacts-verify-postgate','exec')
env={'require':a.require,'_candidate':False,'_closure':False,'spec':{'source_edges':[{'source':{'path':'vendor/pkg/Owned.php','sha256':'abc'},'load_stage':'declaration','target':'Pkg\\Owned'}]},'declared':{},'classes':{'Pkg\\Owned'},'inventory':{'vendor/pkg/Owned.php':'abc'}}
try:exec(block,env);results['vendor_suffix']='PASS'
except ValueError as e:results['vendor_suffix']=str(e)
# Byte preservation and conservative unknown target, no UTF-8 decoding of original bytes.
binary=out/'binary-positive';binary.mkdir(exist_ok=True);data=b'<?php new ("Foreign\\\\'+bytes([255])+b'");\n';(binary/'binary.php').write_bytes(data)
b=c.scan(binary,php='php');assert b['php_files']['binary.php']['sha256']==a.digest(data); assert any(s['resolved_target'] is None for s in b['sites'].values())
results['binary']={'sha256':a.digest(data),'parse_status':b['php_files']['binary.php']['parse_status'],'sites':len(b['sites']),'unresolved':sum(s['resolved_target'] is None for s in b['sites'].values())}
a.write_json(out/'security-results.json',results); print(json.dumps(results))

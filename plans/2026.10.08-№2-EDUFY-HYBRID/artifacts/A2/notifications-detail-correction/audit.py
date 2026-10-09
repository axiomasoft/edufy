from pathlib import Path
import json,hashlib,subprocess
ROOT=Path('/home/vostrikov/projects/edufy');OUT=Path(__file__).resolve().parent
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
read=lambda name:json.loads((OUT/name).read_text())
checks=[]
def check(name,condition):
 checks.append({'id':name,'pass':bool(condition)})
 if not condition:raise AssertionError(name)
check('cwd_gitroot',Path.cwd()==ROOT and subprocess.check_output(['git','rev-parse','--show-toplevel'],text=True).strip()==str(ROOT))
caps=read('capability-map.json')['capabilities'];defaults=read('default-map.json')['defaults'];methods=read('method-map.json')['methods'];pm=read('parameter-map.json');cases=read('case-map.json')['cases'];surfaces=read('surface-map.json')['surfaces'];branches=read('branch-map.json')['cases'];preserve=read('preservation-map.json')['cases'];inventory=read('source-inventory.json')['files'];target=read('target-receipt.json');env=read('implementation-envelope.json')
for key,actual,expected in [('capabilities',len(caps),30),('defaults',len(defaults),22),('methods',len(methods),24),('parameters',len(pm['parameters']),47),('constructors_plus_command_handles',len(pm['signatures']),16),('source_php',len(inventory),45),('execution_cases',len(cases),186),('surface_cases',len(surfaces),18),('local_alternate_cases',len(branches),48),('preservation_cases',len(preserve),117),('target_cases',target['result']['case_count'],118)]:check('count.'+key,actual==expected)
check('source_set_exact',set(p['path'] for p in inventory)==set(str(p.relative_to(ROOT)) for p in (ROOT/'Modules/Notifications').rglob('*.php')))
for p in inventory:check('source_byte.'+p['path'],sha(ROOT/p['path'])==p['sha256'])
for m in methods:
 check('method.'+m['id'],m['source']['sha256']==sha(ROOT/m['source']['path']) and 1<=m['source']['line']<=m['first_effect']['line']<=m['range_end'])
 check('method_cases.'+m['id'],set(m['case_ids'])=={c['id'] for c in cases if c.get('source_record_id')==m['id']})
 check('actual_first_effect.'+m['id'],m['first_effect_expression'] in (ROOT/m['source']['path']).read_text().splitlines()[m['first_effect']['line']-1])
for p in pm['parameters']:
 check('parameter.'+p['id'],p['name'] in p['existing_declaration'] and ('$'+p['name']) in p['planned_declaration'] and (p['planned_declaration'].endswith('= []') if p['existing_type']=='array' else '|false|null $'+p['name']+' = null' in p['planned_declaration']))
for entry in caps:
 check('capability.'+entry['capability'],entry['available'] is False and (bool(entry['case_ids']) or entry['disposition']=='metadata_only_no_executable_File_seam'))
for d in defaults:check('default.'+d['id'],len(d['case_ids'])==3 and bool(d['method_ids']) and all(any(c['id']==cid for c in cases) for cid in d['case_ids']))
allcases=cases+surfaces+branches+preserve
check('case_ids_unique',len({c['id'] for c in allcases})==len(allcases))
caplookup={e['capability']:e['expected'] for e in caps}
for c in cases:check('envelope.'+c['id'],c['expected']==caplookup[c['capability']])
check('factory_exclusions',sum(c['id'].startswith('ND-S.factory.') for c in surfaces)==2)
check('migration_bodies',sum(c['id'].startswith('ND-S.migration.') for c in surfaces)==12)
check('eleven_helpers',sum(c['id'].startswith('ND-A.foreign-helper.') for c in branches)==11)
check('no_missing_constructor',len([s for s in pm['signatures'] if s['method']=='__construct'])==14)
check('native_event_exists',"'"+read('method-map.json')['input_constants']['event']['name']+"'" in (ROOT/'Modules/Notifications/resources/event-routing.php').read_text())
check('current_contracts23',len(json.loads((ROOT/'architecture/manifests/contracts.json').read_text())['contracts'])==23)
check('current_kernel49',len(json.loads((ROOT/'architecture/manifests/kernel.json').read_text())['files'])==49)
check('helper_readonly',target['helper_unchanged'] and sha(ROOT/'scripts/hybrid/artifacts.py')==target['helper_sha256'])
check('runner_matches',sha(OUT/'signature-probe.php')==target['runner_sha256'])
check('target_exit_stderr',target['exit_code']==0 and (OUT/'target.stderr').read_bytes()==b'')
check('target_cleanup',target['commands'][-1]['argv'][-1]=='down' and target['commands'][-1]['exit_code']==0)
iso=target['commands'][0]['effective_isolation'];check('isolation',iso['services']==['tooling'] and iso['read_only'] and iso['network_mode']=='none' and not iso['ports'] and not iso['database_service'])
for c in target['result']['cases']:
 check('target_case.'+c['case'],c.get('effects',0)==0 and not any(f.split('\\')[0] in ['Identity','Journal','Clubs','Platform','Notifications'] for f in c.get('autoload_attempts',[])))
check('envelope25plus2plus1',env['counts']=={'existing':25,'new':2,'fragment':1,'total':28})
for path in env['existing_owner_paths']:check('envelope_hash.'+path['path'],sha(ROOT/path['path'])==path['sha256'])
# Files hashes after all content is final; audit script itself included, audit outputs excluded to avoid self-hash recursion.
files={str(p.relative_to(ROOT)):sha(p) for p in sorted(OUT.iterdir()) if p.is_file() and p.name not in ['audit.json','terminal-result.json','audit.stdout','audit.stderr']}
detail=OUT.parents[2]/'execution/A2-notifications-detail.md';files[str(detail.relative_to(ROOT))]=sha(detail)
result={'status':'finite_map_and_current_source_PASS_not_owner_source_acceptance','argv':['python3',str(Path(__file__).resolve())],'exit_code':0,'check_count':len(checks),'checks':checks,'coverage':{'capabilities':30,'defaults':22,'methods':24,'parameters':47,'source_php':45,'required_execution_surface_local_preservation_cases':len(allcases),'actual_target_mechanism_cases':118,'source_implementation_cases':0},'files_sha256':files,'dependencies':env['dependencies'],'unresolved':'separate independent detail recheck; no source lease; ND-H1/H2/H3/H4; A2/all15source/B5 pending'}
(OUT/'audit.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n')
print(json.dumps({k:result[k] for k in ['status','exit_code','check_count','coverage']}))

#!/usr/bin/env python3
import ast,hashlib,json,subprocess,sys
from pathlib import Path
sys.dont_write_bytecode=True
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).resolve().parent;PLAN=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID'
def h(p):return hashlib.sha256(p.read_bytes()).hexdigest()
def write(p,x):p.write_text(json.dumps(x,indent=2,ensure_ascii=False)+'\n')
report=PLAN/'execution/A2-contextual-di-executable-expression-fix.md';lease=json.loads((PLAN/'execution/A2-contextual-di-executable-expression-source-lease.json').read_bytes())
peer_report=PLAN/'execution/A2-contextual-di-source-correctness-recheck.md';peer_terminal=PLAN/'artifacts/A2/contextual-di-source-correctness-recheck/terminal-result.json'
assert h(peer_report)==lease['review_report_sha256'] and h(peer_terminal)==lease['review_terminal_sha256'];assert lease['review_report_sha256'] in report.read_text() and lease['review_terminal_sha256'] in report.read_text()
for p,want in lease['paths'].items():assert h(OUT/'before'/(p+'.snapshot'))==want
for p,want in lease['protected_unchanged'].items():assert h(ROOT/p)==want
before=json.loads((OUT/'protected-before.json').read_bytes());after={p:h(ROOT/p) for p in before};assert before==after
check=json.loads((OUT/'check-result.json').read_bytes());assert all(h(ROOT/p)==x for p,x in check['source_hashes'].items())
invocations=json.loads((OUT/'invocations.json').read_bytes());assert len(invocations)==19 and all(x['exit']==0 and x['cleanup']['absent'] and x['cleanup']['compose_down_exit']==0 for x in invocations)
cleanup=json.loads((OUT/'exact-final-cleanup-absence.json').read_bytes());assert cleanup['exit']==1 and json.loads(cleanup['stdout'])==[] and cleanup['ids']==[x['cleanup']['container'] for x in invocations]
recipes=json.loads((ROOT/'architecture/composition/runtime-di-bindings.json').read_bytes());assert len(recipes['recipes'])==18 and sum(x['replaces'] is not None for x in recipes['recipes'])==2
commands=[]
for argv in [['php','-l','scripts/hybrid/source-di.php'],['git','diff','--check','--','scripts/hybrid/source-di.php','scripts/hybrid/test-source-di.py']]:
    r=subprocess.run(argv,cwd=ROOT,capture_output=True,text=True);commands.append({'argv':argv,'exit':r.returncode,'stdout':r.stdout,'stderr':r.stderr});assert r.returncode==0
ast.parse((ROOT/'scripts/hybrid/test-source-di.py').read_text());commands.append({'check':'Python ast.parse exact final test-source-di.py','exit':0})
write(OUT/'final-static-checks.json',commands)
files={str(p.relative_to(ROOT)):h(p) for p in sorted(OUT.rglob('*')) if p.is_file() and p.name not in {'evidence-index.json','terminal-result.json'}};write(OUT/'evidence-index.json',{'schema_version':1,'files':files})
terminal={'status':'AUTHOR_BOUNDED_EXECUTABLE_EXPRESSION_REPAIR_PASS_INDEPENDENT_RECHECK_REQUIRED','report':str(report.relative_to(ROOT)),'report_sha256':h(report),'evidence_index_sha256':h(OUT/'evidence-index.json'),'evidence_files':len(files),'before_source_hashes':lease['paths'],'source_hashes':{p:h(ROOT/p) for p in [*lease['paths'],*lease['protected_unchanged']]},'frozen_peer_report_sha256':h(peer_report),'frozen_peer_terminal_sha256':h(peer_terminal),'focused_host_tests':2,'focused_target_tests':1,'target_subjects':6,'actual_private_mandatory_calls':5,'public_static_declaration_controls':7,'all_target_checks_pass':True,'target_invocations':19,'all_target_command_exits_zero':True,'owned_ids':cleanup['ids'],'all_exact_owned_ids_absent':True,'cleanup_sha256':h(OUT/'exact-final-cleanup-absence.json'),'immutable_protected_inputs':True,'source_symbols_v1_equal_HEAD':check['source_symbols_v1_equal_HEAD'],'eighteen_recipes_two_replacements_preserved':True,'closed_schemas_and_runtime_pins_preserved':True,'technical_stage_status':'RED_Unresolved_dynamic_static_DI_dispatch_unavailable','previous_eleven_retained':True,'current_protected_expression_rows':26,'newly_inventoried_expression_rows':15,'final_stage_current_scanner_witness':str((OUT/'final-technical-stage-analysis.json').relative_to(ROOT)),'commands':[{'driver':'check.py','exit':1,'scope':'focused host tests pass, target stage RED; malformed string-literal bookkeeping assertion preserved'},{'driver':'finish-target.py','exit':0,'scope':'actual focused target test, five private unchanged fresh mandatory contexts; retained-evidence cleanup finish'},{'driver':'current-stage.py','exit':0,'scope':'final scanner identity refresh, genuine stage RED; all19 owned IDs absent'},*commands],'next_dependencies':['fresh independent exact-two-path expression correctness recheck','separate source-backed availability design/review for preserved11 plus newly visible15 expression rows'],'whole_source_native_projection_boot_A2_accepted':False}
write(OUT/'terminal-result.json',terminal)
print(json.dumps({'status':terminal['status'],'report_sha256':h(report),'terminal_sha256':h(OUT/'terminal-result.json'),'evidence_index_sha256':h(OUT/'evidence-index.json'),'files':len(files),'source_hashes':terminal['source_hashes'],'target_invocations':19}))

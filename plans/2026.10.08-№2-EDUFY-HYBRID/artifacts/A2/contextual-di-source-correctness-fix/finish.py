#!/usr/bin/env python3
"""Finalize finite evidence and exact owned resource absence; no aggregate writes."""
import hashlib,json,subprocess
from pathlib import Path
ROOT=Path(__file__).resolve().parents[5];OUT=Path(__file__).resolve().parent
PLAN=OUT.parents[2]
def sha(path):return hashlib.sha256(path.read_bytes()).hexdigest()
def write(path,value):path.write_text(json.dumps(value,indent=2,ensure_ascii=False)+'\n')
final=json.loads((OUT/'frozen-final-source-hashes.json').read_bytes())
assert final=={path:sha(ROOT/path) for path in final}
for source,row in json.loads((OUT/'before/index.json').read_bytes()).items():assert sha(ROOT/row['snapshot'])==row['sha256']
assert sha(PLAN/'execution/A2-contextual-di-source-implementation-review.md')=='1ebeb4ab7f81aaa6ae4468847698dabdd827a2c84b95348d3d4dd942a7d418db'
assert sha(PLAN/'artifacts/A2/contextual-di-source-implementation-review/terminal-result.json')=='6834284d0bd0ef45d3781296e135083803f12b624406e5f4a9ebbf2bb8e8c616'
checks=[]
for path in sorted((OUT/'target-invocations').iterdir()):
    if not path.is_dir():continue
    clean=json.loads((path/'cleanup.json').read_bytes());cid=clean['container']
    before=json.loads((path/'before-inspect.json').read_bytes())[0]
    assert before['Id']==cid and before['HostConfig']['ReadonlyRootfs'] and before['HostConfig']['NetworkMode']=='none' and not before['HostConfig']['PortBindings']
    assert all(not mount['RW'] for mount in before['Mounts'] if mount['Destination']=='/app')
    assert before['Config']['Image']=='sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
    q=subprocess.run(['docker','inspect',cid],capture_output=True,text=True)
    row={'invocation':path.name,'container':cid,'argv':['docker','inspect',cid],'exit':q.returncode,'stdout':q.stdout,'stderr':q.stderr,'exact_absent':q.returncode!=0 and ('no such object: '+cid) in q.stderr.lower()}
    assert row['exact_absent'] and clean['absent'] and clean['compose_down_exit']==0
    checks.append(row)
write(OUT/'final-exact-ID-absence.json',checks)
focused=json.loads((OUT/'focused-results.json').read_bytes());assert len(focused['cases'])==25 and all(c['expectation_met'] for c in focused['cases'])
assert 'Ran 6 tests' in (OUT/'final-unit.stderr').read_text() and 'OK' in (OUT/'final-unit.stderr').read_text()
assert 'Ran 3 tests' in (OUT/'final-pinned-unit.stderr').read_text() and 'OK' in (OUT/'final-pinned-unit.stderr').read_text()
assert json.loads((OUT/'case-join-results.json').read_bytes())['outcome'].startswith('PASS')
assert (ROOT/'scripts/hybrid/source-symbols.php').read_bytes()==subprocess.check_output(['git','show','HEAD:scripts/hybrid/source-symbols.php'],cwd=ROOT)
# Check scoped tracked and untracked source whitespace without touching indexes.
commands=[]
for path in final:
    q=subprocess.run(['git','diff','--no-index','--check','/dev/null',path],cwd=ROOT,capture_output=True,text=True)
    assert q.returncode in (0,1) and not q.stdout and not q.stderr
    commands.append({'argv':['git','diff','--no-index','--check','/dev/null',path],'exit':q.returncode,'expected_exit':'0 or 1 (normal file difference), no whitespace diagnostics'})
write(OUT/'scoped-whitespace.json',commands)
report=PLAN/'execution/A2-contextual-di-source-correctness-fix.md'
rows='\n'.join('| `'+path+'` | `'+value+'` |' for path,value in final.items())
report.write_text('''# A2 contextual DI source correctness repair

**Author bounded correctness PASS; independent source recheck required.** CDS-R1 and CDS-R2 are repaired within the amended exact four-path lease. All fifteen source closures, root projection/native authority, 112 native boots and whole A2 remain pending. The authentic technical stage remains denied on the separately recorded unsupported source mechanisms; this is not product/source acceptance.

Verified cwd and Git root `/home/vostrikov/projects/edufy`. Read AGENTS, ACTIVE, current status/handoff, exact prompt/lease, fixed seam and independent review `1ebeb4ab…` / terminal `6834284d…`. Preserved their bytes and the four original repair sources in `artifacts/A2/contextual-di-source-correctness-fix/before/**.snapshot` plus the SHA index before mutation. Root granted the source-scan.php addition solely for existing DI identity joins and clarified that the full technical-stage positive may remain RED on genuine unsupported mechanisms. No extra schema, source-symbols v1 or runtime/recipe/helper paths were changed.

The PHP scanner now classifies protected instance APIs by PHP method identity while retaining literal members/source spans. Python uses ASCII case folding for protected BoundMethod decisions and class/method proof joins. Existing relay, method-index and controlled bridge joins use case-insensitive identities, retaining their literal descriptors. All nine actual direct/staged/reused calls for `call`, `CALL`, `CaLl`, with a mixed-case BoundMethod class, deny `Raw BoundMethod::call unavailable` before callback proofs. Each path uses unchanged privately registered fresh PHP8.5.8 analysis and a distinct privately issued Community console context. The ordinary reflector query remains a positive control. Synthetic mixed-case declarations separately prove two bridge joins, fourteen guard descriptors and both singleton/BIND and GETCLOSURE relay joins; the fixture grants no runtime admission.

Finite AST decisions were defined before interpreting results: comparisons and foreach inputs are data; keyed arrays and nested structural class-alias lists are data; `::class` supplies class identity rather than a callable. Direct literal callable invocation, finite PHP callback-taking builtins (including named callback arguments), Container `call` callback arguments, first-class syntax and class-evidenced callable escapes are inventoried. Unknown callback arrays/dispatchers, dynamic class/member calls and unknown instance members retain denial. Callback arguments are classified using AST argument identity/position; there is no namespace or data-string allowlist. Ordinary method-identity strings passed as method data remain ordinary source sites. An ordinary generic call still needs the separate source-coverage proof; this repair does not authorize arbitrary callback-taking APIs.

The actual corrected data receipts include RuntimeApplication `['blade', 'php']`, BindingAdmission `['concrete', 'shared']`, both ContextualAdmission `['target_source', 'registration_source']` occurrences, SourceDIAdmission's quoted expected Routing method and both BindingAdmission relay identity arguments. Exact source hashes/spans/bytes show these no longer produce callable rows. A fresh literal-data fixture passes the actual mandatory DI API without a role envelope. Public-static array, string, first-class and positional/named callback fixtures pass the real shipped-declaration proof with mixed-case class/method identity; private, instance-only and unknown declarations deny. Unknown dynamic input denies the actual mandatory API. Exact six-field audit/nine-field members, original source-symbols v1, eighteen recipes/two replacements, full relay/closure/capture and URL-extender relations and current runtime pins remain unchanged.

The byte-identical technical stage advances to `Unresolved dynamic static DI dispatch unavailable`. Its exact remaining eleven rows are preserved in `remaining-genuine-dispatch-dependencies.json`, with source path/hash/symbol, member/site IDs, spans and bytes. They include Application late-static construction/binding/read sites; Container environmentResolver and methodBindings callbacks; the current ContextualAdmission record-driven factory dispatch; executable `[$provider, 'boot']` and `[$concrete, 'newInstance']` arrays. All actual runtime sources are present; current guard pins, the controlled BoundMethod bridge, exact `$this->build($concrete)` callee and eighteen recipe joins pass independently. No unresolved mechanism was granted a success fallback. A next bounded contract/design task should distinguish late-static data reads from executable targets, prove canonical guarded factory/provider callback origins against actual source, and explicitly deny or prove unselected framework callbacks. That task needs independent design review before another source lease; it is not implemented here.

Final changed source hashes:

| Path | SHA256 |
| --- | --- |
'''+rows+'''

Final literal commands, all exit0:

```text
PYTHONDONTWRITEBYTECODE=1 python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/contextual-di-source-correctness-fix/check.py
PYTHONDONTWRITEBYTECODE=1 python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/contextual-di-source-correctness-fix/join-cases.py
PYTHONDONTWRITEBYTECODE=1 python3 scripts/hybrid/test-source-di.py SourceDITests.test_php_case_identity_and_literal_data_use SourceDITests.test_exact_six_maps_and_member_join SourceDITests.test_callable_dynamic_field_and_parameter_attributes_are_not_omitted SourceDITests.test_actual_eighteen_recipes_complete_ast_relay_and_replacements SourceDITests.test_controlled_container_bridge_joins_exact_call_and_guard_implementation SourceDITests.test_caller_forged_analysis_or_context_cannot_mint_fresh_authority
PYTHONDONTWRITEBYTECODE=1 python3 scripts/hybrid/test-source-di.py --php target SourceDITests.test_php_case_identity_and_literal_data_use SourceDITests.test_exact_six_maps_and_member_join SourceDITests.test_callable_dynamic_field_and_parameter_attributes_are_not_omitted
```

The final driver has 25/25 expected outcomes and 27 pinned target invocations; these are mixed positives/expected denials, not release checks. Final scoped units: six host PHP8.4.1 pure AST/compiler/consumer tests and three pinned PHP8.5.8 tests. The compiler's existing host structural parsing is explicit and carries no native authority. Scoped whitespace checks pass for all four sources. Three failed driver attempts, the failed join fixture, an earlier successful source revision and initial data diagnosis remain immutable in their own evidence directories. Driver mistakes (call-only guard verifier applied to resolve; missing selected staged records; source identity drift during a refinement; wrapper registrations counted as fixture registration) were corrected with fresh runs, without deleting original receipts. A pre-driver development recipe-abstract failure was caused by an accidental literal-value predicate and corrected before final checks; its receipt is retained separately.

The authenticated helper inspected the pinned immutable PHP image, rendered contract and actual owned container before every start. Readonly root/project/source fixtures, network none, no ports, no DB or product autoload/source execution, and only exact owned output/cache/tmpfs writes are proven in retained invocation receipts. Every retained invocation, including failed attempts, has compose-down exit0 and an independent final exact-ID absence check. Owned ignored scratch remains under the two uniquely named correctness-fix roots for audit; no live external resource remains. No global Docker operation, .env/other project/SKILL/Swiss/Insiders access, owner/native boot, unchanged full143 suite, commit/push or aggregate state write occurred. Selected immutable runtime/recipe/helper/schema/source-symbols hashes are identical before/after.

The terminal and evidence index provide exact report/input/evidence/cleanup hashes and all owned IDs. Source correctness acceptance remains the independent reviewer's decision. Additional unsupported source availability, root projection join, native authority and whole A2 remain dependencies.
''')
terminal={'status':'AUTHOR_BOUNDED_CORRECTNESS_PASS_WITH_SOURCE_AVAILABILITY_DEPENDENCIES','findings_repaired':['CDS-R1','CDS-R2'],'independent_recheck_required':True,'source_native_whole_A2_accepted':False,'report':str(report.relative_to(ROOT)),'report_sha256':sha(report),'source_hashes':final,'review_report_sha256':sha(PLAN/'execution/A2-contextual-di-source-implementation-review.md'),'review_terminal_sha256':sha(PLAN/'artifacts/A2/contextual-di-source-implementation-review/terminal-result.json'),'focused_cases':25,'unexpected':[],'final_driver_target_invocations':27,'all_retained_target_invocations':len(checks),'owned_ids':[c['container'] for c in checks],'exact_cleanup_absence_sha256':sha(OUT/'final-exact-ID-absence.json'),'immutable_source_inputs_equal':json.loads((OUT/'immutable-before.json').read_bytes())==json.loads((OUT/'immutable-after.json').read_bytes()),'runtime_witness_recipe_sha256':sha(ROOT/'architecture/composition/runtime-di-bindings.json'),'remaining_source_dependencies_sha256':sha(OUT/'remaining-genuine-dispatch-dependencies.json'),'ordinary_data_positive':'actual mandatory DI API with fresh private unchanged context','static_callable_positive':'actual shipped public-static declaration proof; fixture is not product admission','final_commands':[{'command':'PYTHONDONTWRITEBYTECODE=1 python3 '+str(OUT.relative_to(ROOT))+'/check.py','exit':0,'scope':'25 finite outcomes and 27 pure target tooling invocations'},{'command':'PYTHONDONTWRITEBYTECODE=1 python3 '+str(OUT.relative_to(ROOT))+'/join-cases.py','exit':0,'scope':'two mixed-case bridges/14 guards/two relay joins'},{'command':'PYTHONDONTWRITEBYTECODE=1 python3 scripts/hybrid/test-source-di.py SourceDITests.test_php_case_identity_and_literal_data_use SourceDITests.test_exact_six_maps_and_member_join SourceDITests.test_callable_dynamic_field_and_parameter_attributes_are_not_omitted SourceDITests.test_actual_eighteen_recipes_complete_ast_relay_and_replacements SourceDITests.test_controlled_container_bridge_joins_exact_call_and_guard_implementation SourceDITests.test_caller_forged_analysis_or_context_cannot_mint_fresh_authority','exit':0,'scope':'six scoped host tests'},{'command':'PYTHONDONTWRITEBYTECODE=1 python3 scripts/hybrid/test-source-di.py --php target SourceDITests.test_php_case_identity_and_literal_data_use SourceDITests.test_exact_six_maps_and_member_join SourceDITests.test_callable_dynamic_field_and_parameter_attributes_are_not_omitted','exit':0,'scope':'three pinned target tests'}],'remaining_dependencies':['independent exact source correctness recheck','separate contract/design for recorded unsupported source mechanisms','root accepted projection join','native authority','all15 source closure','112 native boots','whole A2']}
write(OUT/'terminal-result.json',terminal)
index={path.relative_to(ROOT).as_posix():sha(path) for path in sorted(OUT.rglob('*')) if path.is_file() and path.name!='evidence-index.json'}
index[str(report.relative_to(ROOT))]=sha(report)
write(OUT/'evidence-index.json',{'evidence':index,'count':len(index),'terminal_sha256':sha(OUT/'terminal-result.json'),'report_sha256':sha(report)})
print(json.dumps({'report_sha256':sha(report),'terminal_sha256':sha(OUT/'terminal-result.json'),'evidence_index_sha256':sha(OUT/'evidence-index.json'),'evidence_files':len(index),'retained_target_invocations':len(checks),'all_exact_absent':all(c['exact_absent'] for c in checks)}))

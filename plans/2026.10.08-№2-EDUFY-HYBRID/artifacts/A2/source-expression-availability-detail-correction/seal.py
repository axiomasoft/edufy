#!/usr/bin/env python3
"""Seal owned correction and protected-input readback without product execution."""
from pathlib import Path
import ast
import hashlib
import json

ROOT=Path('/home/vostrikov/projects/edufy')
PLAN=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT=PLAN/'artifacts/A2/source-expression-availability-detail-correction'
REPORT=PLAN/'execution/A2-source-expression-availability-detail-correction.md'
def sha(path):return hashlib.sha256(path.read_bytes()).hexdigest()
def read(name):return json.loads((OUT/name).read_bytes())
def write(name,value):(OUT/name).write_text(json.dumps(value,ensure_ascii=False,indent=2)+'\n')
inputs=dict(read('inputs-before.json'),**read('additional-helpers-input-before.json'))
final={path:sha(ROOT/path) for path in inputs};changed=[path for path in inputs if inputs[path]!=final[path]]
assert not changed,changed
write('inputs-final.json',final)
checks=read('check-result.json');assert checks['immutable_inputs']==630 and checks['closed_schema_variants']==12
for path in [REPORT,*OUT.glob('*.py')]:
    assert all(line.rstrip()==line for line in path.read_text().splitlines()),str(path)
    if path.suffix=='.py':ast.parse(path.read_text(),filename=str(path))
for path in OUT.glob('*.json'):json.loads(path.read_bytes())
write('final-protected-readback.json',dict(protected_inputs=630,differences=changed,original28_review12_unchanged=True,
    current_source14_unchanged=True,actual_product_AST_runtime_execution=False))
write('artifact-checks.json',dict(owned_python_ast_parse=2,owned_json_parse=True,owned_trailing_whitespace=False,
    originals_preserved=True,new_target_resources=[],schema_construction_only=True))
files={str(path.relative_to(ROOT)):sha(path) for path in [REPORT,*sorted(OUT.rglob('*'))]
       if path.is_file() and path.name not in {'evidence-index.json','terminal-result.json'}}
write('evidence-index.json',dict(schema_version=1,files=files))
terminal=dict(status='PREREQUISITE_CORRECTION_SIGNIFICANT_RECHECK_REQUIRED_FULLCHAIN_HELD',
    finding='AV-D1 prerequisite/dependency correction; no implemented availability claim',
    original_detail_index_verified=28,independent_review_index_verified=12,protected_inputs=630,
    original_expression_rows=26,preserved11=11,new15=15,essential_corrected_routes=['E01','E04','E08','E11','E13'],
    source_fragments=29,schemas_wellformed=2,closed_relation_variants=12,original_bridge_shapes=2,
    actual_source14_hashes=checks['current_source14'],recipes=18,replacements=2,staging_seed_paths=192,
    disjoint_proposed_paths=23,required_correction_controls=17,
    new_AST_checks=0,new_mandatory_consumer_checks=0,new_runtime_checks=0,product_native_boots=0,target_resource_ids=[],
    report=str(REPORT.relative_to(ROOT)),report_sha256=sha(REPORT),
    evidence_index_sha256=sha(OUT/'evidence-index.json'),evidence_files=len(files),
    blockers=checks['missing_executed_prerequisites']+['authentic Foundation app helper parent-getter warm invariant/source phase proof'],
    next_dependency='Independent significant correction recheck; on feasible contracts PASS exact prerequisite authors only, no full integration grant before genuine outer positives and negative controls',
    full_implementation_integration_chain_granted=False,source_native_all15_112boots_fullA2_accepted=False)
write('terminal-result.json',terminal)
assert all(sha(ROOT/path)==expected for path,expected in files.items())
print(json.dumps(dict(status=terminal['status'],report_sha256=terminal['report_sha256'],terminal_sha256=sha(OUT/'terminal-result.json'),
    evidence_index_sha256=terminal['evidence_index_sha256'],evidence_files=len(files),protected_inputs=630)))

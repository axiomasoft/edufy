#!/usr/bin/env python3
"""Seal this detail's own immutable evidence after exact protected-input readback."""
from pathlib import Path
import ast
import hashlib
import json

ROOT=Path('/home/vostrikov/projects/edufy')
PLAN=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT=PLAN/'artifacts/A2/source-expression-availability-detail'
REPORT=PLAN/'execution/A2-source-expression-availability-detail.md'
def sha(path):return hashlib.sha256(path.read_bytes()).hexdigest()
def write(name,value):(OUT/name).write_text(json.dumps(value,ensure_ascii=False,indent=2)+'\n')
inputs=json.loads((OUT/'inputs-before.json').read_bytes())
exclusions=json.loads((OUT/'protected-input-readback.json').read_bytes())['excluded_concurrent_native_lane']
current={name:sha(ROOT/name) for name in inputs}
differences=[name for name in inputs if name not in exclusions and current[name]!=inputs[name]]
assert not differences,differences
write('inputs-final.json',current)
write('final-protected-readback.json',dict(invariant_entries=len(inputs)-len(exclusions),availability_input_differences=differences,
    excluded_concurrent_native_observations={name:dict(before_sha256=inputs[name],final_sha256=current[name],reason=row['reason']) for name,row in exclusions.items()}))
for path in [REPORT,*OUT.glob('*.py')]:
    lines=path.read_text().splitlines()
    assert all(line.rstrip()==line for line in lines),str(path)
    if path.suffix=='.py':ast.parse(path.read_text(),filename=str(path))
for path in OUT.glob('*.json'):json.loads(path.read_bytes())
write('artifact-checks.json',dict(owned_python_ast_parse=3,owned_report_and_python_trailing_whitespace=False,
    owned_json_parse=True,protected_input_readback=True,semantic_php_or_product_execution=False))
files={str(path.relative_to(ROOT)):sha(path) for path in [REPORT,*sorted(OUT.rglob('*'))]
       if path.is_file() and path.name not in {'evidence-index.json','terminal-result.json'}}
write('evidence-index.json',dict(schema_version=1,files=files))
terminal=dict(status='DETAIL_READY_FOR_INDEPENDENT_REVIEW_IMPLEMENTATION_HELD',expression_rows=26,preserved11=11,new15=15,
    named_origin_source_spans=58,declaration_source_spans=6,technical_recipes=18,existing_replacements=2,
    accepted_peer_hashes_authenticated=205,protected_invariant_inputs=len(inputs)-len(exclusions),
    schema_shapes=9,schema_mutation_denials=45,proposed_negative_control_families=20,
    report=str(REPORT.relative_to(ROOT)),report_sha256=sha(REPORT),
    evidence_index_sha256=sha(OUT/'evidence-index.json'),evidence_files=len(files),
    actual_new_ast_scans=0,actual_new_mandatory_consumer_checks=0,actual_runtime_product_boots=0,target_resource_ids=[],
    material_limitations=['lexical source spans are not new AST descriptors','unsupported configure/method-binding/cold-global and missing-stage environment origins remain denied',
        'new schema checks are shape controls only','native exact4 concurrent observations excluded with retained before/after hashes'],
    retained_failed_check_attempts=5,next_dependency='independent exact detail review, then on PASS disjoint AV-R/AV-S/AV-C leases',
    source_native_all15_112boots_fullA2_accepted=False)
write('terminal-result.json',terminal)
assert all(sha(ROOT/path)==expected for path,expected in files.items())
print(json.dumps(dict(status=terminal['status'],report_sha256=terminal['report_sha256'],terminal_sha256=sha(OUT/'terminal-result.json'),
    evidence_index_sha256=terminal['evidence_index_sha256'],evidence_files=len(files),protected_inputs=terminal['protected_invariant_inputs'])))

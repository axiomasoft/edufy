#!/usr/bin/env python3
"""Validate owned proposed schemas/readback only. Never invokes product code."""
from pathlib import Path
import copy
import hashlib
import json
from jsonschema import Draft202012Validator

ROOT=Path('/home/vostrikov/projects/edufy')
OUT=ROOT/'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/source-expression-availability-detail'
def read(name): return json.loads((OUT/name).read_bytes())
def write(name,obj): (OUT/name).write_text(json.dumps(obj,ensure_ascii=False,indent=2)+'\n')
schema=read('proposed-relation.schema.json')
Draft202012Validator.check_schema(schema)
Draft202012Validator.check_schema(read('proposed-origin.schema.json'))
validator=Draft202012Validator(schema)
bridges=read('retained-bridges.json')
for row in bridges:validator.validate(row['descriptor'])
build=next(row['descriptor'] for row in bridges if row['descriptor']['callee']['symbol'].endswith('::resolve'))
expression=read('sites26.json')[2]
descriptor=dict(path=expression['original']['path'],sha256=expression['original']['sha256'],symbol=expression['original']['enclosing_symbol'],byte_span=expression['original']['call_span'])
common=dict(kind='source_expression_relation',member_id=expression['member_id'],parent=descriptor,operand=descriptor,
    ordinary_site_ids=expression['original']['site_ids'],entry=build['entry'],callee=descriptor,
    guard_descriptors=build['guard_descriptors'],origins=[],scope=dict(runtime='selected_runtime',process='selected_process',application_class='App\\Runtime\\RuntimeApplication'))
examples={
    'binding_factory':dict(recipe_ids=['di.base.recipe.03'],bridge_id='0'*64),
    'context_factory':dict(record_ids=[]),
    'callback_ledger':dict(tables=['extenders']),
    'provider_boot':dict(provider_record_ids=['framework.provider.Events.EventServiceProvider'],method='boot'),
    'scope_writer':dict(writer_callsites=[build['entry']]),
    'callable_conversion':dict(parent_bridge_id='0'*64,conversion='first_class_callable'),
    'late_static_value':dict(declaring_class='Illuminate\\Foundation\\Application',member='VERSION',access='read'),
    'blocked_parent':dict(override=build['entry'],reason='selfbuilding_denied'),
    'unavailable':dict(reason='environment_origin_absent'),
}
cases=[]
for mechanism,contract in examples.items():
    row=dict(common,mechanism=mechanism,contract=contract);validator.validate(row)
    cases.append(dict(label=mechanism,scope='schema shape only; descriptors/bridge IDs intentionally not admission proof',valid_shape=True))
    for mutation in ['extra_top_field','extra_contract_field','unknown_mechanism','missing_member','invalid_hash']:
        altered=copy.deepcopy(row)
        if mutation=='extra_top_field':altered['accepted']=True
        elif mutation=='extra_contract_field':altered['contract']['allow_namespace']='Illuminate'
        elif mutation=='unknown_mechanism':altered['mechanism']='anything'
        elif mutation=='missing_member':del altered['member_id']
        else:altered['member_id']='not-a-hash'
        assert list(validator.iter_errors(altered)),(mechanism,mutation)
        cases.append(dict(label=mechanism+'/'+mutation,rejected_shape=True))
inputs=read('inputs-before.json')
after={name:hashlib.sha256((ROOT/name).read_bytes()).hexdigest() for name in inputs}
write('inputs-after.json',after)
differences=[name for name in inputs if inputs[name]!=after[name]]
excluded={name:'root-confirmed disjoint active native exact4 writer lease; observed only, not used by availability detail' for name in [
    'scripts/hybrid/build-native-authority.py','scripts/hybrid/test-native-build-record.py','scripts/hybrid/native-build-record.schema.json']}
invariant_differences=[name for name in differences if name not in excluded]
write('protected-input-readback.json',dict(observed_entries=len(inputs),invariant_entries=len(inputs)-len(excluded),
    observed_differences=differences,invariant_differences=invariant_differences,availability_inputs_unchanged=not invariant_differences,
    excluded_concurrent_native_lane={name:dict(reason=reason,before_sha256=inputs[name],after_sha256=after[name]) for name,reason in excluded.items()}))
assert not invariant_differences,invariant_differences
write('schema-checks.json',dict(schemas_valid=2,existing_bridge_shapes_valid=2,new_variant_shapes=9,
    mutation_shapes_rejected=45,cases=cases,actual_admission_executed=False))
print(json.dumps(dict(status='DETAIL_CHECKS_PASS',protected_inputs=len(inputs)-len(excluded),observed_concurrent_native_changes=len(differences),new_variant_shapes=9,mutation_shapes_rejected=45)))

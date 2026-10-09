#!/usr/bin/env python3
"""Read-only whole genuine stage probe; rejected drafts cannot publish authority."""
import copy, gzip, importlib.util, json, os, sys, tempfile
from collections import Counter
from pathlib import Path
sys.path.insert(0, str(Path.cwd() / 'scripts/hybrid'))
import artifacts as a
spec = importlib.util.spec_from_file_location('genuine_stage3_source_coverage', a.ROOT / 'scripts/hybrid/source-coverage.py')
c = importlib.util.module_from_spec(spec); sys.modules[spec.name] = c; spec.loader.exec_module(c)
stage = a.ROOT / 'storage/hybrid/a2-resume-stages-20261009/community-preparation-3'
scratch = a.ROOT / 'storage/hybrid/a2-resume-compiler-20261009/genuine-stage3'
evidence = a.ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/resume-compiler/genuine-stage3'
scratch.mkdir(parents=True, exist_ok=True); evidence.mkdir(parents=True, exist_ok=True)
def compressed(name, value):
    with tempfile.NamedTemporaryFile(dir=evidence, delete=False) as stream:
        temporary = stream.name
        with gzip.GzipFile(fileobj=stream, mode='wb', mtime=0) as zipped: zipped.write(a.canonical(value) + b'\n')
    os.replace(temporary, evidence / (name + '.json.gz'))
print('authoritative_inspection_start', flush=True)
inspection = a.invoke_projection('inspect', stage / 'artifact.json', stage, None, 'target')
a.write_json(evidence / 'inspection.json', inspection)
print('full_fresh_target_scan_start', flush=True)
analysis, symbols, native = c._analysis(stage, php='target', scratch=scratch, _include_native=True)
compressed('analysis', analysis); compressed('symbols', symbols); a.write_json(evidence / 'native.json', native)
print('finite_language_family_probe_start', flush=True)
relations = {row['member_id']: row for row in analysis['di']['guard_bridges'].values() if row.get('kind') == 'source_expression_relation'}
protected = {key: row for key, row in analysis['di']['members'].items() if row['dispatch'] in {'dynamic_static', 'static_value', 'reflection_execution'} or row['dispatch'] == 'static_callable' and row['static_class'] is None}
language = {}; blocked = {}; reasons = Counter()
for key, row in protected.items():
    if key in relations and relations[key]['mechanism'] != 'unavailable': continue
    try:
        family = c.source_di.verify_language_static(stage, analysis, row, inspection['classmap'])
        language[key] = family
    except ValueError as error:
        blocked[key] = {'row': row, 'reason': str(error)}; reasons[str(error).split(':')[0]] += 1
compressed('language-families', language); compressed('remaining-protected-blockers', blocked)
counts = Counter('/'.join(row['row']['path'].split('/')[:3]) if row['row']['path'].startswith('vendor/') else '/'.join(row['row']['path'].split('/')[:2]) for row in blocked.values())
a.write_json(evidence / 'family-result.json', {'source_consumer_acceptance': False, 'protected': len(protected), 'language_families': len(language), 'remaining': len(blocked), 'by_reason': dict(reasons.most_common()), 'by_package': dict(counts.most_common())})
print('actual_outer_consumers_start', flush=True)
# The incomplete/unresolved drafts remain explicit rejected proposals. A null
# target records the actual scanner result and cannot satisfy the source gate.
coverage = copy.deepcopy(analysis); edges = {}; unresolved = []
for key, site in analysis['sites'].items():
    kind = site['token_kind']; target = site['resolved_target']
    if kind in c.NONLOADING:
        coverage['classifications'][key] = {'load_stage': 'declaration', 'resolution': 'nonloading', 'nonloading_reason': c.NONLOADING[kind]}; continue
    stage_name = 'declaration' if kind in {'inheritance','trait','attribute','type'} or kind.startswith('declaration_') else 'active_resolution'
    relation = next((value for value in relations.values() if key in value['ordinary_site_ids'] and value['mechanism'] != 'unavailable'), None) if target is None else None
    lang = next((value for mid, value in language.items() if key in protected[mid]['site_ids']), None) if target is None else None
    lookup = symbols['lookups'].get(key, {})
    if lang is not None and kind in {'dynamic_method','static_access'}: resolution = 'language_static'; target = 'language-static:' + a.digest(a.canonical(lang))
    elif relation is not None and kind in {'dynamic_class','dynamic_function','dynamic_method','static_access'}: resolution = 'source_expression'; target = 'source-expression:' + relation['member_id']
    elif kind == 'include' and target is not None: resolution = 'include'
    elif lookup.get('status') in {'same_file_function','same_file_prior_const'}: resolution = 'source'
    elif lookup.get('status') == 'native': resolution = 'internal'
    else:
        resolution = 'classmap'
        if target is None or target not in inspection['classmap']: unresolved.append(key)
    coverage['classifications'][key] = {'load_stage': stage_name, 'resolution': resolution, 'edge_id': key}
    edges[key] = {'source': {'path': site['path'], 'sha256': analysis['php_files'][site['path']]['sha256']}, 'target': target, 'load_stage': stage_name}
compressed('draft-coverage', coverage); compressed('draft-edges', edges); a.write_json(evidence / 'unresolved-classification-sites.json', unresolved)
composition = json.loads((stage / 'runtime/composition.json').read_bytes()); packages = json.loads((stage / 'runtime/packages.json').read_bytes())
process = composition['profiles']['community']['processes']['console']; selected = {'process': process, 'records': {key: composition['records'][key] for key in process['records']}}
outcomes = {}
for name in ('direct','staged','reused'):
    try:
        if name == 'direct': value = c.verify_coverage(stage, coverage, edges, inspection['classmap'], native, php='target', packages=packages, process_composition=selected, records=composition['records'], proof_executor=c.trusted_execute, staged_composition=composition, runtime='community', role='console', scratch=scratch)
        elif name == 'staged': value = c.verify_staged_gate(stage, coverage, edges, composition, 'community', inspection, packages, php='target', scratch=scratch)
        else: value = c.verify_reused_staged(stage, coverage, edges, composition, 'community', 'console', inspection, packages, php='target', scratch=scratch)
        outcomes[name] = {'status':'outer_returned','returned':value}
    except (ValueError, OSError, KeyError) as error: outcomes[name] = {'status':'rejected','error':str(error)}
result = {'status':'OUTER_CONSUMERS_HELD','source_consumer_acceptance':False,'stage':str(stage.relative_to(a.ROOT)),'php_files':len(analysis['php_files']),'sites':len(analysis['sites']),'members':len(analysis['di']['members']),'protected_members':len(protected),'finite_language_members':len(language),'remaining_protected':len(blocked),'unresolved_classification_sites':len(unresolved),'draft_inputs_are_authority':False,'consumers':outcomes,'inventory_sha256':a.digest(a.canonical(a.file_inventory(stage))),'audit_sha256':a.digest(c.source_di.audit_bytes(analysis['di']))}
a.write_json(evidence / 'result.json', result)
print(json.dumps(result, ensure_ascii=False), flush=True)

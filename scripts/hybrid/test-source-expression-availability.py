#!/usr/bin/env python3
"""Fresh technical discovery and genuine outer source consumers; no forged authority."""
import argparse
import gzip
import os
import tempfile
import importlib.util
import json
from pathlib import Path
import shutil
import sys

from artifacts import ROOT, canonical, digest, file_inventory, local, require, write_json
import composition

spec = importlib.util.spec_from_file_location('availability_source_coverage', ROOT / 'scripts/hybrid/source-coverage.py')
c = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = c
spec.loader.exec_module(c)
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'


def make_stage(scratch):
    stage = scratch / 'stage'
    require(not stage.exists(), 'Fresh discovery stage required')
    seed = json.loads((PLAN / 'artifacts/A2/source-expression-availability-detail-correction/staging-seed.json').read_bytes())
    paths = set(seed['mandatory_seed_files']) | c.source_di.ESSENTIAL_SOURCE_PATHS | set(c.source_di._GUARD_SOURCE_HASHES)
    paths |= {c.source_di.RECIPE_PATH, 'app/Runtime/CallbackAdmission.php', 'vendor/composer/autoload_classmap.php'}
    for path in sorted(paths):
        source = local(path)
        target = stage / path
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(source, target)
    return stage


def write_compressed(path, value):
    # Large whole-package scanner evidence never leaves a second raw byte copy.
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as temporary:
        temporary_name = temporary.name
        with gzip.GzipFile(fileobj=temporary, mode='wb', mtime=0) as compressed:
            compressed.write(canonical(value) + b'\n')
    os.replace(temporary_name, path)


def discovery(stage, args, evidence):
    analysis, symbols, native = c._analysis(stage, php=args.php, scratch=args.scratch_root, _include_native=True)
    write_compressed(evidence / 'analysis.json.gz', analysis)
    write_compressed(evidence / 'symbols.json.gz', symbols)
    write_compressed(evidence / 'native.json.gz', native)
    write_json(evidence / 'stage-inventory.json', file_inventory(stage))
    old = json.loads((PLAN / 'artifacts/A2/source-expression-availability-detail/sites26.json').read_bytes())
    mapping = []
    for prior in old:
        anchor = prior['original']
        matches = {key: row for key, row in analysis['di']['members'].items()
                   if row['path'] == anchor['path'] and row['call_span'] == anchor['call_span']
                   and row['dispatch'] == anchor['dispatch'] and row['enclosing_symbol'] == anchor['enclosing_symbol']}
        mapping.append({'label': prior['label'], 'old_member_id': prior['member_id'], 'new_members': matches})
    write_json(evidence / 'original26-mapping.json', mapping)
    protected = {key: row for key, row in analysis['di']['members'].items()
                 if row['dispatch'] in {'dynamic_static', 'static_value', 'reflection_execution'}
                 or row['dispatch'] == 'static_callable' and row['static_class'] is None}
    joined = {row['member_id']: row for row in analysis['di']['guard_bridges'].values()
              if row.get('kind') == 'source_expression_relation'}
    blockers = [{'member_id': key, 'member': row, 'reason': 'missing finite relation' if key not in joined else joined[key]['contract'].get('reason', 'unsupported')}
                for key, row in protected.items() if key not in joined or joined[key]['mechanism'] == 'unavailable' or row['dispatch'] == 'reflection_execution' and joined[key]['mechanism'] != 'blocked_parent']
    write_json(evidence / 'discovery-blockers.json', blockers)
    recipes = json.loads((stage / c.source_di.RECIPE_PATH).read_bytes())
    refreshed = c.source_di.refresh_recipe_witnesses(stage, recipes, analysis)
    write_json(evidence / 'candidate-runtime-di-bindings.json', refreshed)
    result = {'status': 'fresh_discovery_complete', 'source_consumer_acceptance': False,
              'stage': str(stage.relative_to(ROOT)), 'stage_inventory_sha256': digest(canonical(file_inventory(stage))),
              'php_files': len(analysis['php_files']), 'sites': len(analysis['sites']), 'members': len(analysis['di']['members']),
              'protected_members': len(protected), 'relations': len(joined), 'blocked_members': len(blockers),
              'recipes': len(refreshed['recipes']), 'replacements': sum(row['replaces'] is not None for row in refreshed['recipes'])}
    write_json(evidence / 'discovery-result.json', result)
    return result


def consumers(stage, args, evidence):
    require(all([args.coverage, args.edges, args.composition, args.inspection, args.packages]),
            'Actual builder stage coverage/edges/composition/inspection/packages are required for outer consumers')
    read = lambda path: json.loads(local(path).read_bytes())
    coverage, edges, composed, inspection, packages = map(read, [args.coverage, args.edges, args.composition, args.inspection, args.packages])
    require(set(composed['profiles']) == {args.runtime}, 'Whole actual selected runtime composition required')
    process = composed['profiles'][args.runtime]['processes'][args.process]
    selected = {'process': process, 'records': {key: composed['records'][key] for key in process['records']}}
    outcomes = {}
    for name in ('direct', 'staged', 'reused'):
        try:
            if name == 'direct':
                native = c.internal_symbols(php=args.php, scratch=args.scratch_root)
                returned = c.verify_coverage(stage, coverage, edges, inspection['classmap'], native, php=args.php,
                    packages=packages, process_composition=selected, records=composed['records'], proof_executor=c.trusted_execute,
                    staged_composition=composed, runtime=args.runtime, role=args.process, scratch=args.scratch_root)
            elif name == 'staged':
                returned = c.verify_staged_gate(stage, coverage, edges, composed, args.runtime, inspection, packages,
                    php=args.php, scratch=args.scratch_root)
            else:
                returned = c.verify_reused_staged(stage, coverage, edges, composed, args.runtime, args.process, inspection, packages,
                    php=args.php, scratch=args.scratch_root)
            outcomes[name] = {'status': 'outer_returned', 'returned': returned}
        except (ValueError, OSError, KeyError) as error:
            outcomes[name] = {'status': 'rejected', 'error': str(error)}
    result = {'status': 'OUTER_CONSUMERS_PASS' if all(row['status'] == 'outer_returned' for row in outcomes.values()) else 'OUTER_CONSUMERS_HELD',
              'runtime': args.runtime, 'process': args.process, 'consumers': outcomes, 'stage_inventory': file_inventory(stage)}
    write_json(evidence / 'selected-consumers-result.json', result)
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', default='target')
    parser.add_argument('--mode', choices=['discovery', 'selected-consumers'], required=True)
    parser.add_argument('--runtime', default='community')
    parser.add_argument('--process', default='console')
    parser.add_argument('--scratch-root', required=True)
    parser.add_argument('--evidence-root', required=True)
    parser.add_argument('--stage')
    for key in ('coverage', 'edges', 'composition', 'inspection', 'packages'):
        parser.add_argument('--' + key)
    args = parser.parse_args()
    scratch = local(args.scratch_root, exists=False)
    require(scratch.is_relative_to(ROOT / 'storage/hybrid') and len(scratch.relative_to(ROOT / 'storage/hybrid').parts) >= 1,
            'Owned bounded scratch required')
    scratch.mkdir(parents=True, exist_ok=True)
    evidence = local(args.evidence_root, exists=False)
    require(evidence.is_relative_to(PLAN / 'artifacts/A2/resume-compiler'), 'New compiler evidence root required')
    evidence.mkdir(parents=True, exist_ok=True)
    stage = local(args.stage) if args.stage else make_stage(scratch)
    require(stage != scratch and not scratch.is_relative_to(stage), 'Stage must remain readonly input outside execution output')
    result = discovery(stage, args, evidence) if args.mode == 'discovery' else consumers(stage, args, evidence)
    print(json.dumps(result if args.mode == 'discovery' else {key: value for key, value in result.items() if key != 'stage_inventory'}, ensure_ascii=False))
    return 0 if result['status'] in {'fresh_discovery_complete', 'OUTER_CONSUMERS_PASS'} else 1


if __name__ == '__main__':
    raise SystemExit(main())

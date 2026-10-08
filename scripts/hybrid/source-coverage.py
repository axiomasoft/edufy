#!/usr/bin/env python3
"""Offline AST coverage gate. Owner attribution and actual seam harnesses are separate inputs."""
import argparse
import json
from pathlib import Path
import subprocess
import tempfile

from artifacts import ROOT, canonical, digest, file_inventory, local, require, safe_relative, target_php, write_json

SCANNER = ROOT / 'scripts/hybrid/source-scan.php'
STAGES = {'declaration', 'boot', 'active_resolution', 'inert_body'}
NONLOADING = {'import_only': 'syntactic_import', 'namespace_marker': 'syntactic_namespace',
              'class_string_literal': 'syntactic_class_literal',
              'declaration_class_string_literal': 'syntactic_class_literal'}


def exact(value, fields, name):
    require(isinstance(value, dict) and set(value) == set(fields), 'Invalid ' + name + ' fields')


def scanner_identity():
    # Parser dependency changes must also invalidate coverage, not just wrapper changes.
    parser = file_inventory(ROOT / 'vendor/nikic/php-parser/lib')
    return {'path': SCANNER.relative_to(ROOT).as_posix(), 'sha256': digest(SCANNER.read_bytes()),
            'version': 'ast-coverage-v1/php-parser-' + digest(canonical(parser))}


def scan(root, *, php='target'):
    root = local(root)
    paths = sorted(path for path in file_inventory(root) if path.endswith('.php'))
    request = {'root': str(root), 'paths': paths}
    if php == 'target':
        temporary = ROOT / 'storage/hybrid/source-coverage'
        temporary.mkdir(parents=True, exist_ok=True)
        with tempfile.TemporaryDirectory(prefix='scan-', dir=temporary) as output:
            request_path = Path(output) / 'request.json'
            write_json(request_path, dict(request, root='/app/' + root.relative_to(ROOT).as_posix()))
            result = target_php([str(SCANNER), '--input', str(request_path)], Path(output))
    else:
        result = subprocess.run([php, str(SCANNER)], input=canonical(request).decode(),
                                capture_output=True, text=True, cwd=ROOT)
    require(result.returncode == 0, 'AST scanner failed: ' + result.stderr[-2000:])
    data = json.loads(result.stdout)
    exact(data, {'php_files', 'sites'}, 'scanner result')
    return {'scanner': scanner_identity(), **data, 'classifications': {}}


def subject_fingerprint(coverage, classmap, packages, process_composition):
    """No coverage/proof/final-artifact digest: the proof cannot hash itself."""
    return digest(canonical({'source': {p: f['sha256'] for p, f in coverage['php_files'].items()},
                             'classmap': classmap, 'packages': packages,
                             'process_composition': process_composition}))


def proof_schema(proof, edge, fingerprint, requirements, records):
    """Integrity and semantic floor only; this never establishes harness correctness."""
    exact(proof, {'schema_version', 'subject_sha256', 'seam_id', 'operation_id',
                  'admission_record_ids', 'runner', 'toolchain', 'cases'}, 'admission proof')
    require(type(proof['schema_version']) is int and proof['schema_version'] == 1, 'Proof schema version')
    require(proof['subject_sha256'] == fingerprint, 'Stale/noncyclic proof subject')
    for field in ('seam_id', 'operation_id', 'admission_record_ids'):
        require(proof[field] == edge[field], 'Proof/edge ' + field + ' mismatch')
    exact(proof['runner'], {'path', 'sha256'}, 'proof runner')
    runner = local(proof['runner']['path'])
    require(digest(runner.read_bytes()) == proof['runner']['sha256'], 'Proof runner bytes differ')
    exact(proof['toolchain'], {'php_version', 'image_digest'}, 'proof toolchain')
    require(proof['toolchain']['php_version'] == '8.5.8', 'Proof requires target PHP 8.5.8')
    require(proof['toolchain']['image_digest'] == 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad',
            'Proof image digest differs from target tooling')
    require(isinstance(requirements, dict) and requirements, 'Independent actual-entrypoint cases required')
    require(isinstance(proof['cases'], dict) and set(proof['cases']) == set(requirements), 'Exact proof case coverage required')
    covered = set()
    effects = {'constructor', 'callback', 'serialize', 'unserialize', 'failed', 'db', 'network', 'dispatch'}
    for case_id, expected in requirements.items():
        exact(expected, {'admission_record_id', 'entrypoint', 'scenario', 'capability', 'envelope',
                         'foreign_paths', 'foreign_classes'}, 'required harness case')
        record_id = expected['admission_record_id']
        require(record_id in edge['admission_record_ids'] and record_id in records, 'Unknown case admission')
        record = records[record_id]
        require(record['disposition'] == 'pending_capability' and record['capability'] == expected['capability'], 'Case capability differs')
        exact(expected['entrypoint'], {'kind', 'target'}, 'actual entrypoint')
        require(expected['entrypoint'] == {'kind': record['kind'], 'target': record['target']}, 'Fake/direct admission entrypoint')
        require(record['kind'] in {'route', 'command', 'handler', 'job', 'fsm', 'binding'}, 'Unsupported entrypoint')
        require(expected['scenario'] in {'invoke', 'alias', 'nested', 'failure', 'retry', 'sync'}, 'Unknown harness scenario')
        exact(expected['envelope'], {'error'}, 'expected unavailable envelope')
        exact(expected['envelope']['error'], {'code', 'operation', 'owner', 'reason'}, 'expected unavailable error')
        error = expected['envelope']['error']
        require(error['code'] == 'capability_unavailable' and error['operation'] in {edge['operation_id'], record_id, expected['capability']}
                and isinstance(error['owner'], str) and error['owner'] and isinstance(error['reason'], str) and error['reason'], 'Wrong expected unavailable envelope')
        require(expected['foreign_paths'] and expected['foreign_classes'], 'Missing foreign absence probes')
        case = proof['cases'][case_id]
        exact(case, {'requirement', 'outcome'}, 'proof case')
        require(case['requirement'] == expected, 'Proof entrypoint/alias/scenario differs')
        outcome = case['outcome']
        exact(outcome, {'exception', 'envelope', 'foreign_source_absent', 'foreign_class_absent',
                        'foreign_autoload_attempts', 'effects'}, 'proof outcome')
        require(outcome['exception'] == 'App\\Runtime\\CapabilityUnavailable', 'Named CapabilityUnavailable required')
        require(outcome['envelope'] == expected['envelope'], 'Wrong unavailable envelope')
        require(outcome['foreign_source_absent'] is True and outcome['foreign_class_absent'] is True, 'Foreign source/class present')
        require(type(outcome['foreign_autoload_attempts']) is int and outcome['foreign_autoload_attempts'] == 0, 'Foreign autoload attempt')
        exact(outcome['effects'], effects, 'effect counters')
        require(all(type(v) is int and v == 0 for v in outcome['effects'].values()), 'Unavailable invocation produced effects')
        covered.add(record_id)
    require(covered == set(edge['admission_record_ids']), 'Missing admission case')
    return {'status': 'semantic_schema_only_harness_pending', 'cases': len(requirements)}


def verify_coverage(root, coverage, edges, classmap, internal_symbols, *, php='target', packages=None,
                    process_composition=None, records=None, admission_requirements=None, proof_executor=None):
    """Recompute every shipped PHP/site; accept no inventory or classification omissions.

    `classmap` comes from the builder's authoritative offline Composer inspection.
    `internal_symbols` is a map of classes/functions/constants from the target toolchain.
    Inert acceptance is deliberately unavailable until a trusted actual-entrypoint executor
    and independently derived exact case requirements are integrated; JSON is no witness.
    """
    root = local(root)
    exact(coverage, {'scanner', 'php_files', 'sites', 'classifications'}, 'coverage')
    current = scan(root, php=php)
    for field in ('scanner', 'php_files', 'sites'):
        require(coverage[field] == current[field], 'Coverage ' + field + ' differs from staged bytes')
    require(all(f['parse_status'] == 'parsed' for f in current['php_files'].values()), 'PHP parse uncertainty')
    require(set(coverage['classifications']) == set(current['sites']), 'Exact site classifications required')
    require(isinstance(edges, dict), 'Named source edges required')
    require(isinstance(classmap, dict), 'Authoritative classmap required')
    for name, path in classmap.items():
        require(isinstance(name, str) and path in current['php_files'], 'Classmap source absent: ' + str(name))
    exact(internal_symbols, {'classes', 'functions', 'constants'}, 'internal symbols')
    for symbols in internal_symbols.values():
        require(isinstance(symbols, (list, set, tuple)) and all(isinstance(s, str) for s in symbols), 'Invalid internal symbols')
    aliases = (process_composition or {}).get('process', {}).get('aliases', {})
    used_edges = set()
    for site_id, site in current['sites'].items():
        classification = coverage['classifications'][site_id]
        require(isinstance(classification, dict), 'Invalid classification')
        require(classification.get('load_stage') in STAGES, 'Unknown load stage')
        kind = site['token_kind']
        target = site['resolved_target']
        if kind in {'inheritance', 'trait', 'attribute', 'type'} or kind.startswith('declaration_'):
            require(classification['load_stage'] == 'declaration', 'Declaration dependency cannot hide behind body admission')
        if 'nonloading_reason' in classification:
            exact(classification, {'load_stage', 'resolution', 'nonloading_reason'}, 'nonloading classification')
            require(classification['resolution'] == 'nonloading' and kind in NONLOADING
                    and classification['nonloading_reason'] == NONLOADING[kind], 'No syntactic nonloading proof')
            continue
        exact(classification, {'load_stage', 'resolution', 'edge_id'}, 'loading classification')
        edge_id = classification['edge_id']
        require(edge_id in edges, 'Missing classified source edge')
        edge = edges[edge_id]
        used_edges.add(edge_id)
        require(edge['load_stage'] == classification['load_stage'], 'Site/edge stage differs')
        source = edge['source']
        require(source['path'] == site['path'] and source['sha256'] == current['php_files'][site['path']]['sha256'],
                'Stale source edge bytes')
        # Conservative floor: no claimed finite dynamic set without an AST-backed resolver.
        require(target is not None, 'Unresolved dynamic/name target: ' + site_id)
        if classification['load_stage'] == 'inert_body':
            require(site['enclosing_symbol'] != '<file>', 'Top-level boot dependency cannot be inert')
            require(all(edge.get(k) for k in ('seam_id', 'operation_id', 'admission_record_ids', 'proof')), 'Missing inert admission')
            require(proof_executor is not None and admission_requirements is not None,
                    'Actual registered-entrypoint proof executor is pending; proof JSON cannot accept inert body')
            # No acceptance until the harness integration is independently reviewed.
            raise ValueError('Inert harness acceptance is pending independent actual-entrypoint integration')
        if kind == 'include':
            relative = safe_relative(target).as_posix()
            require(relative in current['php_files'] and classification['resolution'] == 'include', 'Unclosed include target')
            resolved = relative
        elif classification['resolution'] == 'alias':
            require(target in aliases, 'Unknown process alias')
            resolved = aliases[target]
            require(resolved in classmap or resolved in internal_symbols['classes'], 'Unclosed alias target')
        else:
            resolved = target
            base_kind = kind.removeprefix('declaration_')
            internal_kind = 'functions' if base_kind == 'function_call' else 'constants' if base_kind == 'constant' else 'classes'
            if classification['resolution'] == 'classmap':
                require(internal_kind == 'classes' and target in classmap, 'Unclosed classmap reference: ' + target)
            else:
                require(classification['resolution'] == 'internal' and target in internal_symbols[internal_kind],
                        'Unclosed internal reference: ' + target)
        require(edge['target'] == resolved, 'Site/edge resolved target differs')
    require(used_edges == set(edges), 'Exact classified edge inventory required')
    return {'status': 'source_coverage_verified', 'php_files': len(current['php_files']),
            'sites': len(current['sites']), 'edges': len(used_edges), 'inert_body': 'pending_actual_harness'}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('command', choices=['scan', 'verify'])
    parser.add_argument('--root', required=True)
    parser.add_argument('--coverage', required=True)
    parser.add_argument('--inputs')
    parser.add_argument('--php', default='target')
    args = parser.parse_args()
    try:
        if args.command == 'scan':
            write_json(local(args.coverage, exists=False), scan(args.root, php=args.php))
            print(json.dumps({'status': 'pending_classification', 'coverage': args.coverage}))
        else:
            require(args.inputs is not None, 'Verifier inputs required')
            inputs = json.loads(local(args.inputs).read_bytes())
            result = verify_coverage(args.root, json.loads(local(args.coverage).read_bytes()), php=args.php, **inputs)
            print(json.dumps(result, sort_keys=True))
    except (ValueError, OSError, json.JSONDecodeError) as error:
        print(str(error), file=__import__('sys').stderr)
        return 1
    return 0


if __name__ == '__main__':
    raise SystemExit(main())

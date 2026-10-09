#!/usr/bin/env python3
"""Offline AST coverage gate. Owner attribution and actual seam harnesses are separate inputs."""
import argparse
import importlib.util
import json
from pathlib import Path
import subprocess
import tempfile
from dataclasses import dataclass
import sys
import weakref

from artifacts import ROOT, canonical, digest, file_inventory, local, require, safe_relative, target_php, write_json

if 'edufy_source_di' not in sys.modules:
    _di_spec = importlib.util.spec_from_file_location('edufy_source_di', ROOT / 'scripts/hybrid/source-di.py')
    source_di = importlib.util.module_from_spec(_di_spec)
    sys.modules['edufy_source_di'] = source_di
    _di_spec.loader.exec_module(source_di)
else:
    source_di = sys.modules['edufy_source_di']

SCANNER = ROOT / 'scripts/hybrid/source-scan.php'
STAGES = {'declaration', 'boot', 'active_resolution', 'inert_body'}
NONLOADING = {'import_only': 'syntactic_import', 'namespace_marker': 'syntactic_namespace',
              'class_string_literal': 'syntactic_class_literal',
              'declaration_class_string_literal': 'syntactic_class_literal',
              'event_name_literal': 'symbolic_event_identifier',
              'type_metadata_name': 'syntactic_signature_type_metadata'}
RUNNER = ROOT / 'tests/Architecture/Runtime/SourceCoverage/entrypoint-runner.php'
INTERNAL_COLLECTOR = ROOT / 'tests/Architecture/Runtime/SourceCoverage/internal-symbols.php'
SYMBOL_HELPER = ROOT / 'scripts/hybrid/source-symbols.php'
DI_HELPER = ROOT / 'scripts/hybrid/source-di.php'
SCRATCH_ROOT = ROOT / 'storage/hybrid/source-coverage'
IMAGE_DIGEST = 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
_SCANNED_SUBJECT = object()
_FRESH_ANALYSES = {}
_ANALYSIS_CACHE = {}
_STAGED_ANALYSES = {}


class _FreshAnalysis(dict):
    __slots__ = ('__weakref__',)


def exact(value, fields, name):
    require(isinstance(value, dict) and set(value) == set(fields), 'Invalid ' + name + ' fields')


def scanner_identity(native=None):
    # Parser dependency changes must also invalidate coverage, not just wrapper changes.
    parser = file_inventory(ROOT / 'vendor/nikic/php-parser/lib')
    return {'path': SCANNER.relative_to(ROOT).as_posix(), 'sha256': digest(SCANNER.read_bytes()),
            'version': 'ast-coverage-v2/php-parser-' + digest(canonical(parser))
                + '/symbols-' + digest(SYMBOL_HELPER.read_bytes())
                + '/di-' + digest(DI_HELPER.read_bytes())
                + '/di-consumer-' + digest((ROOT / 'scripts/hybrid/source-di.py').read_bytes())
                + '/di-schema-' + digest((ROOT / 'scripts/hybrid/source-di.schema.json').read_bytes())
                + '/di-recipes-schema-' + digest((ROOT / 'scripts/hybrid/runtime-di-bindings.schema.json').read_bytes())
                + '/di-compiler-' + digest((ROOT / 'scripts/hybrid/composition.py').read_bytes())
                + '/collector-' + digest(INTERNAL_COLLECTOR.read_bytes())
                + ('/native-' + digest(canonical(native)) if native is not None else '')}


def _target_scan(request_path, directory):
    # Docker's large log chunks can replace split UTF-8 sequences. Keep exact
    # scanner bytes in this verifier-owned writable temp directory instead.
    output_path = directory / 'result.json'
    capture = ('$request=$argv[1];$output=$argv[2];$scanner=$argv[3];'
        '$argv=[$scanner,"--input",$request];ob_start();require $scanner;'
        '$bytes=ob_get_clean();'
        'if(file_put_contents($output,$bytes)!==strlen($bytes)){throw new RuntimeException("Scanner capture write failed");}'
        'echo json_encode(["sha256"=>hash("sha256",$bytes),"bytes"=>strlen($bytes)],JSON_THROW_ON_ERROR)."\\n";')
    result = target_php(['-r', capture, '--', str(request_path), str(output_path), str(SCANNER)], directory, readonly_inputs=[request_path])
    require(result.returncode == 0, 'AST scanner failed: ' + result.stderr[-2000:])
    receipt = json.loads(result.stdout)
    exact(receipt, {'sha256', 'bytes'}, 'scanner capture receipt')
    require(type(receipt['bytes']) is int and receipt['bytes'] >= 0
            and isinstance(receipt['sha256'], str) and len(receipt['sha256']) == 64,
            'Invalid scanner capture receipt types')
    require(output_path.is_file() and not output_path.is_symlink()
            and output_path.resolve() == output_path, 'Missing/unsafe scanner capture result')
    data = output_path.read_bytes()
    require(len(data) == receipt['bytes'] and digest(data) == receipt['sha256'], 'Scanner capture bytes/hash differ')
    return data


def _analysis(root, *, php='target', scratch=None, _include_native=False):
    root = local(root)
    inventory = file_inventory(root)
    php_inventory = {path: sha256 for path, sha256 in inventory.items() if path.endswith('.php')}
    paths = sorted(php_inventory)
    native = internal_symbols(php=php, scratch=scratch)
    record_path = next((path for path in [root / 'runtime/composition.json', root / 'architecture/manifests/composition.json'] if path.is_file()), None)
    structural_records = json.loads(record_path.read_bytes()).get('records', {}) if record_path else {}
    request = {'root': str(root), 'paths': paths, 'mode': 'analysis', 'native': native, 'records': structural_records}
    if not (root / source_di.RECIPE_PATH).is_file():
        request['recipes'] = json.loads((ROOT / source_di.RECIPE_PATH).read_bytes())
    identity = scanner_identity(native)
    recipes = json.loads((root / source_di.RECIPE_PATH).read_bytes()) if (root / source_di.RECIPE_PATH).is_file() else request['recipes']
    cache_key = digest(canonical({'root': str(root), 'php': php, 'files': php_inventory,
        'scanner': identity, 'native': native, 'records': structural_records, 'recipes': recipes}))
    cached = _ANALYSIS_CACHE.get(cache_key)
    if cached is not None:
        coverage, symbols, issued_native, symbols_hash = cached
        require(symbols_hash == digest(canonical(symbols)), 'Cached source symbols changed')
        issued = _FRESH_ANALYSES.get(id(coverage))
        require(issued is not None and issued[0]() is coverage and issued[1] == digest(canonical(coverage))
                and issued[2] == id(issued_native) and issued[3] == digest(canonical(issued_native)),
                'Cached internally issued source analysis changed')
        return (coverage, symbols, issued_native) if _include_native else (coverage, symbols)
    if php == 'target':
        temporary = local(scratch, exists=False) if scratch is not None else SCRATCH_ROOT
        temporary.mkdir(parents=True, exist_ok=True)
        with tempfile.TemporaryDirectory(prefix='scan-', dir=temporary) as output:
            request_path = Path(output) / 'request.json'
            write_json(request_path, dict(request, root='/app/' + root.relative_to(ROOT).as_posix()))
            data = _target_scan(request_path, Path(output))
    else:
        result = subprocess.run([php, str(SCANNER)], input=canonical(request).decode(),
                                capture_output=True, text=True, cwd=ROOT)
        require(result.returncode == 0, 'AST scanner failed: ' + result.stderr[-2000:])
        data = result.stdout
    data = json.loads(data)
    exact(data, {'php_files', 'sites', 'symbols', 'di'}, 'scanner result')
    symbols = data.pop('symbols')
    exact(symbols, {'schema_version', 'php_files', 'functions', 'constants', 'runtime_producers', 'lookups', 'callbacks'}, 'source symbols')
    require(type(symbols['schema_version']) is int and symbols['schema_version'] == 1, 'Source symbol schema')
    require(symbols['php_files'] == {p: meta['sha256'] for p, meta in data['php_files'].items()}, 'Source symbol inventory differs')
    require(file_inventory(root) == inventory, 'Source inventory changed during AST scan')
    require(scanner_identity(native) == identity, 'Scanner implementation changed during AST scan')
    coverage = _FreshAnalysis({'scanner': identity, **data, 'classifications': {}})
    source_di.validate_audit(coverage)
    identity = id(coverage)
    _FRESH_ANALYSES[identity] = (weakref.ref(coverage, lambda _: _FRESH_ANALYSES.pop(identity, None)),
        digest(canonical(coverage)), id(native), digest(canonical(native)))
    _ANALYSIS_CACHE.clear()  # Retain only one internally issued whole-stage AST epoch.
    _ANALYSIS_CACHE[cache_key] = (coverage, symbols, native, digest(canonical(symbols)))
    return (coverage, symbols, native) if _include_native else (coverage, symbols)


@dataclass(frozen=True, eq=False)
class SourceAdmissionContext:
    _key: object
    root: str
    analysis: object
    analysis_sha256: str
    scanner_sha256: str
    native_sha256: str
    selected_sha256: str
    runtime: object
    role: object
    classmap: object = None
    classmap_sha256: object = None


def _canonical_selection(analysis, runtime, role, supplied=None, root=ROOT):
    if runtime is None or role is None:
        require(not source_di._protected(analysis['di']), 'DI runtime/role/canonical structural inputs required')
        return None, {'schema_version': 1, 'recipes': []}
    from composition import compile_structure_inputs
    canon = compile_structure_inputs(ROOT, strict=False, di_subject=(root, analysis, runtime))[0]['composition']
    require(runtime in canon['profiles'] and role in canon['profiles'][runtime]['processes'], 'DI canonical runtime/role required')
    process = canon['profiles'][runtime]['processes'][role]
    selected = {'runtime': runtime, 'role': role, 'process': process,
                'records': {key: canon['records'][key] for key in process['records']}}
    if supplied is not None:
        require(supplied == {'process': process, 'records': selected['records']}, 'DI supplied/canonical selected projection differs')
    recipes = json.loads((ROOT / source_di.RECIPE_PATH).read_bytes())
    return selected, recipes


def _mint_context(root, analysis, native, selected, runtime, role, classmap=None):
    issued = _FRESH_ANALYSES.get(id(analysis))
    require(issued is not None and issued[0]() is analysis and issued[1] == digest(canonical(analysis))
            and issued[2] == id(native) and issued[3] == digest(canonical(native)), 'Only unchanged internally fresh analysis can mint DI context')
    context = SourceAdmissionContext(source_di._CONTEXT_KEY, str(root), analysis, digest(canonical(analysis)),
        digest(canonical(analysis['scanner'])), digest(canonical(native)), digest(canonical(selected)), runtime, role, classmap, digest(canonical(classmap)))
    source_di._ISSUED_CONTEXTS[context] = True
    return context


def scan(root, *, php='target', scratch=None):
    return _analysis(root, php=php, scratch=scratch)[0]


def source_symbols(root, *, php='target', scratch=None):
    """Authoritative offline declarations/lookups; callers cannot supply availability."""
    coverage, symbols = _analysis(root, php=php, scratch=scratch)
    require(all(f['parse_status'] == 'parsed' for f in coverage['php_files'].values()), 'PHP parse uncertainty')
    return symbols


def subject_fingerprint(coverage, classmap, packages, process_composition):
    """No coverage/proof/final-artifact digest: the proof cannot hash itself."""
    return digest(canonical({'source': {p: f['sha256'] for p, f in coverage['php_files'].items()},
                             'classmap': classmap, 'packages': packages,
                             'process_composition': process_composition}))


def internal_symbols(*, php='target', scratch=None):
    """Collect only internal symbols in a fresh process, without Composer/product autoload."""
    temporary = local(scratch, exists=False) if scratch is not None else SCRATCH_ROOT
    temporary.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix='internals-', dir=temporary) as directory:
        if php == 'target':
            result = target_php([str(INTERNAL_COLLECTOR)], Path(directory))
        else:
            result = subprocess.run([php, str(INTERNAL_COLLECTOR)], capture_output=True, text=True)
        require(result.returncode == 0, 'Internal symbol collector failed: ' + result.stderr[-2000:])
        value = json.loads(result.stdout)
        exact(value, {'classes', 'functions', 'constants'}, 'internal symbols')
        return value


def derive_requirements(root, edge, sites, classmap, composition, runtime, role):
    """Fail closed outside concrete pending route/console replacement semantics."""
    process = composition['profiles'][runtime]['processes'][role]
    requirements = {}
    selected = set(process['records'])
    matching_sites = [site for site in sites.values() if site['path'] == edge['source']['path']
                      and site['resolved_target'] == edge['target'] and site['token_kind'] not in NONLOADING]
    require(matching_sites, 'Inert seam has no exact source site')
    require(edge['target'] not in classmap, 'Inert foreign target is shipped/loadable')
    namespace = edge['target'].split('\\')[0]
    require(namespace not in composition['profiles'][runtime]['modules'], 'Owner source cannot be hidden as foreign inert')
    foreign_paths = ['Modules/' + namespace]
    require(not (root / foreign_paths[0]).exists(), 'Foreign source physically present')
    for key in edge['admission_record_ids']:
        require(key in composition['records'], 'Unknown inert admission record')
        require(composition['records'][key]['kind'] in {'route', 'command'},
                'Unsupported actual-entrypoint semantics: ' + composition['records'][key]['kind'])
    enclosing = {site['enclosing_symbol'] for site in matching_sites}
    derived_admissions = set()
    for key, record in composition['records'].items():
        entry = None
        if record['kind'] == 'route':
            entry = record.get('action', '').replace('@', '::', 1)
        elif record['kind'] in {'command', 'job', 'handler'} and record.get('class'):
            entry = record['class'] + '::' + record.get('method', 'handle')
        elif record['kind'] == 'binding' and record.get('concrete'):
            if any(symbol.startswith(record['concrete'] + '::') for symbol in enclosing):
                raise ValueError('Unsupported alternate container path to inert seam')
        if entry in enclosing and record.get('disposition') in {'active', 'pending_capability'}:
            derived_admissions.add(key)
    require(derived_admissions == set(edge['admission_record_ids']), 'Exact independently derived admission record coverage required')
    for record_id in edge['admission_record_ids']:
        require(record_id in composition['records'], 'Unknown inert admission record')
        record = composition['records'][record_id]
        require(record['kind'] in {'route', 'command'}, 'Unsupported actual-entrypoint semantics: ' + record['kind'])
        require(record['disposition'] == 'pending_capability' and record['capability'], 'Pending executable admission required')
        if record_id not in selected:
            continue
        require(role in record['processes'], 'Admission process set differs')
        provider = record.get('provider')
        require(provider in process['providers'], 'Actual registered provider required')
        provider_records = [r for r in composition['records'].values()
                            if r['kind'] == 'provider' and r['target'] == provider and r['id'] in selected]
        require(len(provider_records) == 1, 'Exact selected provider provenance required')
        if record['kind'] == 'route':
            require(role == 'http' and not record.get('middleware'), 'Unsupported route role/middleware semantics')
            action = record['action']
            require('@' in action and '{' not in record['uri'], 'Unsupported dynamic route invocation')
            target_class, method = action.split('@', 1)
            require(all(site['enclosing_symbol'] == target_class + '::' + method for site in matching_sites),
                    'Route admission does not cover enclosing seam')
        else:
            require(role == 'console', 'Unsupported command role semantics')
            target_class = record['class']
            require(all(site['enclosing_symbol'] == target_class + '::handle' for site in matching_sites),
                    'Command admission does not cover enclosing seam')
            require(record.get('signature', record['target']) == record['target'], 'Unsupported command argument/alias semantics')
        require(classmap.get(target_class) == edge['source']['path'], 'Admission target/source differs')
        capability = composition.get('capabilities', {}).get(record['capability'])
        require(isinstance(capability, dict) and capability.get('available') is False,
                'Inert unavailable capability must be explicit')
        envelope = {'error': {'code': 'capability_unavailable', 'operation': record['capability'],
                             'owner': capability['owner'], 'reason': capability['reason']}}
        methods = record['methods'] if record['kind'] == 'route' else [None]
        for method in methods:
            entrypoint = {'kind': record['kind'], 'target': record['target']}
            if method is not None:
                entrypoint['http_method'] = method
            requirements[role + ':' + record_id + ':invoke' + (':' + method if method else '')] = {
                'admission_record_id': record_id, 'entrypoint': entrypoint,
                'scenario': 'invoke', 'capability': record['capability'], 'envelope': envelope,
                'foreign_paths': foreign_paths, 'foreign_classes': [edge['target']]}
    return requirements


def trusted_execute(root, composition, runtime, role, requirements, *, php='target'):
    require(php == 'target', 'Actual inert invocation requires pinned target toolchain')
    SCRATCH_ROOT.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix='invoke-', dir=SCRATCH_ROOT) as directory:
        output = Path(directory)
        request = {'root': '/app/' + root.relative_to(ROOT).as_posix(), 'runtime': runtime,
                   'role': role, 'composition': composition, 'requirements': requirements,
                   'scratch': '/app/' + output.relative_to(ROOT).as_posix()}
        write_json(output / 'request.json', request)
        result = target_php([str(RUNNER), '--input', str(output / 'request.json')], output)
        require(result.returncode == 0, 'Actual framework invocation failed: ' + result.stderr[-2000:] + result.stdout[-2000:])
        value = json.loads(result.stdout)
        exact(value, {'cases', 'observation_limits', 'php_version'}, 'actual runner result')
        require(value['php_version'] == '8.5.8', 'Actual invocation target version differs')
        return value


def verify_staged_gate(root, coverage, edges, composition, runtime, inspection, packages, *, php='target', scratch=None):
    """Builder inspection is authority; proof JSON never supplies a classmap or executable."""
    root = local(root)
    require(set(composition['profiles']) == {runtime}, 'Exact staged owner composition required')
    require(isinstance(inspection.get('classmap'), dict), 'Authoritative staged inspection required')
    inventory = file_inventory(root)
    records = composition['records']
    for record in records.values():
        source = record.get('source', {})
        require(source.get('path') in inventory and inventory[source['path']] == source.get('sha256'),
                'Stale/missing staged registration source: ' + record['id'])
        if record['kind'] == 'provider':
            require(inspection['classmap'].get(record['target']) == source['path'], 'Staged provider class/source provenance differs')
        for callback in record.get('callbacks', {}).values():
            if callback is not None:
                require(inventory.get(callback['path']) == callback['sha256'], 'Stale staged callback source')
                require(callback['path'] == source['path'] and type(callback['line']) is int
                        and 0 < callback['line'] <= len((root / callback['path']).read_bytes().splitlines()),
                        'Staged callback source/line provenance differs')
    rescanned, source_inventory, symbols = _analysis(root, php=php, scratch=scratch, _include_native=True)
    for record in records.values():
        if record['kind'] == 'handler' and record.get('event_semantics') == 'symbolic':
            require(any(site['path'] == record['source']['path'] and site['token_kind'] == 'event_name_literal'
                        and site['resolved_target'] == record['event'] for site in rescanned['sites'].values()),
                    'Symbolic event needs actual AST registration-role evidence')
    classmap = inspection['classmap']
    results = {}
    for role, process in composition['profiles'][runtime]['processes'].items():
        selected = {'process': process, 'records': {key: records[key] for key in process['records']}}
        canonical_selected, _ = _canonical_selection(rescanned, runtime, role, selected, root)
        context = _mint_context(root, rescanned, symbols, canonical_selected, runtime, role, classmap)
        results[role] = verify_coverage(root, coverage, edges, classmap, symbols, php=php, packages=packages,
                                      process_composition=selected, records=records,
                                      proof_executor=trusted_execute, staged_composition=composition,
                                      runtime=runtime, role=role, _verified_scan=rescanned,
                                      _verified_symbols=source_inventory, _verified_native=symbols,
                                      _verified_di=rescanned['di'], _di_context=context,
                                      _scan_authority=_SCANNED_SUBJECT, scratch=scratch)
    # Only a successful real staged consumer issues a reusable unchanged tuple.
    _STAGED_ANALYSES[(str(root), runtime)] = (rescanned, source_inventory, symbols,
        digest(canonical(coverage)), digest(canonical(edges)), digest(canonical(composition)),
        digest(canonical(inspection)), digest(canonical(packages)))
    return {'status': 'staged_source_verified', 'processes': results}



def verify_reused_staged(root, coverage, edges, composition, runtime, role, inspection, packages, *, php='target', scratch=None):
    root = local(root)
    issued = _STAGED_ANALYSES.get((str(root), runtime))
    require(issued is not None, 'Real successful staged consumer required before tuple reuse')
    analysis, source_inventory, native, *fingerprints = issued
    require(fingerprints == [digest(canonical(value)) for value in (coverage, edges, composition, inspection, packages)],
            'Reused staged consumer input fingerprint differs')
    process = composition['profiles'][runtime]['processes'][role]
    supplied = {'process': process, 'records': {key: composition['records'][key] for key in process['records']}}
    selected, _ = _canonical_selection(analysis, runtime, role, supplied, root)
    context = _mint_context(root, analysis, native, selected, runtime, role, inspection['classmap'])
    return verify_coverage(root, coverage, edges, inspection['classmap'], native, php=php, packages=packages,
        process_composition=supplied, records=composition['records'], proof_executor=trusted_execute,
        staged_composition=composition, runtime=runtime, role=role, _verified_scan=analysis,
        _verified_symbols=source_inventory, _verified_native=native, _verified_di=analysis['di'],
        _di_context=context, _scan_authority=_SCANNED_SUBJECT, scratch=scratch)

def verify_accepted_bundle(root, pointer, statuses, canon):
    from artifacts import INPUT_MANIFESTS, build_projection, read_json, selected_composition, verify
    exact(pointer, {'path', 'sha256'}, 'accepted bundle pointer')
    bundle_path = local(root / safe_relative(pointer['path']))
    require(digest(bundle_path.read_bytes()) == pointer['sha256'], 'Accepted bundle bytes changed')
    bundle = read_json(bundle_path)
    exact(bundle, {'schema_version', 'profiles'}, 'accepted source bundle')
    accepted = {runtime for runtime, status in statuses.items() if status == 'accepted'}
    require(type(bundle['schema_version']) is int and bundle['schema_version'] == 1, 'Unknown source bundle schema')
    require(set(bundle['profiles']) == accepted, 'Exact accepted bundle profile set required')
    for runtime, entry in bundle['profiles'].items():
        exact(entry, {'artifact', 'coverage'}, 'accepted profile bundle')
        for field in ('artifact', 'coverage'):
            exact(entry[field], {'path', 'sha256'}, field + ' bundle pointer')
        artifact_path = local(root / safe_relative(entry['artifact']['path']))
        coverage_path = local(root / safe_relative(entry['coverage']['path']))
        require(artifact_path.name == 'artifact.json', 'Bundle requires immutable artifact.json')
        require(digest(artifact_path.read_bytes()) == entry['artifact']['sha256'], 'Bundle artifact hash differs')
        require(digest(coverage_path.read_bytes()) == entry['coverage']['sha256'], 'Bundle coverage hash differs')
        staged = artifact_path.parent
        verify(staged, php='target')
        receipt = read_json(artifact_path)
        require(receipt['runtime'] == runtime, 'Accepted artifact owner differs')
        require(read_json(staged / 'runtime/composition.json') == selected_composition(canon, runtime),
                'Accepted artifact record/process/capability canon drift')
        source = read_json(staged / 'runtime/source.json')
        require(source['source_edges_coverage']['sha256'] == entry['coverage']['sha256'], 'Accepted coverage pointer differs')
        require((staged / source['source_edges_coverage']['path']).read_bytes() == coverage_path.read_bytes(), 'Accepted coverage bytes differ')
        def edge_projection(edge):
            value = dict(edge)
            if 'proof' in value:
                value['proof'] = {'sha256': value['proof']['sha256']}
            return value
        expected_edges = {key: edge_projection(edge) for key, edge in canon['source_edges'].items() if edge['runtime'] == runtime}
        actual_edges = {edge.get('id'): edge_projection(edge) for edge in source['source_edges']}
        require(actual_edges == expected_edges, 'Accepted classified source edge canon drift')
        manifests = {name: read_json(root / ('architecture/manifests/' + name + '.json')) for name in INPUT_MANIFESTS}
        manifests['composition'] = canon
        require(source['source_files'] == manifests['artifacts']['profiles'][runtime]['source_files'], 'Accepted source inventory canon drift')
        require(receipt.get('input_manifest_hashing') == 'build_projection_v1', 'Acyclic build provenance required')
        require(receipt['input_manifest_sha256'] == {name: digest(canonical(build_projection(name, value)))
                for name, value in manifests.items()}, 'Accepted source/record/callback/capability/package build provenance drift')
    return {'status': 'accepted_staged_bundle_verified', 'profiles': len(accepted)}


def bundle_entry(artifact_root):
    """Produce external acceptance data only from an already verified final artifact."""
    from artifacts import read_json, verify
    artifact_root = local(artifact_root)
    verify(artifact_root, php='target')
    receipt_path = artifact_root / 'artifact.json'
    receipt = read_json(receipt_path)
    pointer = read_json(artifact_root / 'runtime/source.json')['source_edges_coverage']
    coverage_path = artifact_root / safe_relative(pointer['path'])
    return receipt['runtime'], {'artifact': {'path': receipt_path.relative_to(ROOT).as_posix(), 'sha256': digest(receipt_path.read_bytes())},
                                'coverage': {'path': coverage_path.relative_to(ROOT).as_posix(), 'sha256': digest(coverage_path.read_bytes())}}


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
        entrypoint_fields = {'kind', 'target', 'http_method'} if record['kind'] == 'route' else {'kind', 'target'}
        exact(expected['entrypoint'], entrypoint_fields, 'actual entrypoint')
        require(expected['entrypoint']['kind'] == record['kind'] and expected['entrypoint']['target'] == record['target'], 'Fake/direct admission entrypoint')
        if record['kind'] == 'route':
            require(expected['entrypoint']['http_method'] in record['methods'], 'Unregistered HTTP method')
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
                    process_composition=None, records=None, admission_requirements=None, proof_executor=None,
                    staged_composition=None, runtime=None, role=None, _verified_scan=None, _verified_symbols=None,
                    _verified_native=None, _verified_di=None, _di_context=None, _scan_authority=None, scratch=None):
    """Recompute every shipped PHP/site; accept no inventory or classification omissions.

    `classmap` comes from the builder's authoritative offline Composer inspection.
    `internal_symbols` is a map of classes/functions/constants from the target toolchain.
    Inert acceptance requires the fixed actual-entrypoint executor and independently
    derived exact case requirements; stored proof JSON alone is no witness.
    """
    root = local(root)
    exact(coverage, {'scanner', 'php_files', 'sites', 'classifications', 'di'}, 'coverage')
    require((_verified_scan is None and _verified_symbols is None and _verified_native is None and _verified_di is None and _di_context is None)
            or (_verified_scan is not None and _verified_symbols is not None and _verified_native is not None
                and _verified_di is not None and _di_context is not None and _scan_authority is _SCANNED_SUBJECT),
            'Untrusted supplied staged scan/symbols')
    if _verified_scan is None:
        current, source_inventory, native = _analysis(root, php=php, scratch=scratch, _include_native=True)
    else:
        current, source_inventory, native = _verified_scan, _verified_symbols, _verified_native
    for field in ('scanner', 'php_files', 'sites', 'di'):
        require(coverage[field] == current[field], 'Coverage ' + field + ' differs from staged bytes')
    require(all(f['parse_status'] == 'parsed' for f in current['php_files'].values()), 'PHP parse uncertainty')
    require(set(coverage['classifications']) == set(current['sites']), 'Exact site classifications required')
    exact(internal_symbols, {'classes', 'functions', 'constants'}, 'internal symbols')
    require({kind: sorted(set(names)) for kind, names in internal_symbols.items()} == native,
            'Supplied internal inventory differs from fresh native symbols')
    selected, recipes = _canonical_selection(current, runtime, role, process_composition, root)
    if _verified_scan is None:
        context = _mint_context(root, current, native, selected, runtime, role, classmap)
    else:
        require(_verified_di is current['di'] and isinstance(_di_context, SourceAdmissionContext)
                and _di_context.scanner_sha256 == digest(canonical(current['scanner']))
                and _di_context.native_sha256 == digest(canonical(native)), 'DI internally scanned tuple/context differs')
        context = _di_context
    source_di.verify_di_admission(root, current, selected, recipes, _context=context)
    callback_companions = {}
    audited_calls = set()
    for callback_id, callback in source_inventory['callbacks'].items():
        if callback['disposition'] != 'literal_function_lookup':
            continue
        related = [callback_id, callback['dispatcher_site_id']]
        if callback['string_site_id'] is not None:
            related.append(callback['string_site_id'])
            callback_companions[callback['string_site_id']] = callback_id
        for site_id in related:
            classification = coverage['classifications'][site_id]
            require(classification.get('load_stage') in {'boot', 'active_resolution'}
                    and classification.get('resolution') in {'internal', 'source'},
                    'Literal callback requires active authoritative function classification')
        audited_calls.add((callback['path'], callback['sha256'], tuple(callback['call_span'])))
    require(not any(p['mechanism'] in {'eval', 'dynamic_define'}
                    or p['mechanism'] == 'runtime_callback'
                    and (p['path'], p['sha256'], tuple(p['byte_span'])) not in audited_calls
                    for p in source_inventory['runtime_producers']), 'Unaudited runtime symbol/callback producer')
    require(isinstance(edges, dict), 'Named source edges required')
    require(isinstance(classmap, dict), 'Authoritative classmap required')
    for name, path in classmap.items():
        require(isinstance(name, str) and path in current['php_files'], 'Classmap source absent: ' + str(name))
    exact(internal_symbols, {'classes', 'functions', 'constants'}, 'internal symbols')
    for symbols in internal_symbols.values():
        require(isinstance(symbols, (list, set, tuple)) and all(isinstance(s, str) for s in symbols), 'Invalid internal symbols')
    require({kind: sorted(set(names)) for kind, names in internal_symbols.items()} == native,
            'Supplied internal inventory differs from fresh native symbols')
    internal_symbols = native
    aliases = (process_composition or {}).get('process', {}).get('aliases', {})
    used_edges = set()
    invoked_edges = set()
    for site_id, site in current['sites'].items():
        classification = coverage['classifications'][site_id]
        require(isinstance(classification, dict), 'Invalid classification')
        require(classification.get('load_stage') in STAGES, 'Unknown load stage')
        kind = site['token_kind']
        target = site['resolved_target']
        if site_id in callback_companions:
            target = source_inventory['lookups'][site_id]['selected']
        if kind in {'inheritance', 'trait', 'attribute', 'type', 'type_metadata_name'} or kind.startswith('declaration_'):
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
        lookup = source_inventory['lookups'].get(site_id, {})
        guarded_app = (classification['resolution'] == 'source' and kind == 'function_call'
                       and lookup.get('status') == 'exact_name_availability_pending'
                       and bool(lookup.get('candidates')) and lookup['candidates'][-1] == 'app')
        if guarded_app:
            target = source_di.verify_guarded_app_lookup(root, current, source_inventory, site_id)
        if classification['resolution'] == 'language_static':
            require(kind in {'dynamic_method', 'static_access'}
                    and classification['load_stage'] == 'active_resolution', 'Only loading literal language-static sites use family proof')
            rows = [row for row in current['di']['members'].values() if site_id in row['site_ids']]
            require(len(rows) == 1, 'Language-static exact member/site join required')
            family = source_di.verify_language_static(root, current, rows[0], classmap)
            require(edge['target'] == 'language-static:' + digest(canonical(family)), 'Language-static actual finite family differs')
            continue
        if classification['resolution'] == 'source_expression':
            require(target is None and kind in {'dynamic_class', 'dynamic_function', 'dynamic_method', 'static_access'},
                    'Source-expression classification cannot hide an ordinary loading dependency')
            candidates = [relation for relation in current['di']['guard_bridges'].values()
                          if relation.get('kind') == 'source_expression_relation' and relation['mechanism'] != 'unavailable'
                          and site_id in relation['ordinary_site_ids'] and edge['target'] == 'source-expression:' + relation['member_id']]
            require(len(candidates) == 1 and classification['load_stage'] == 'active_resolution',
                    'Exact already-verified selected source-expression/site relation required')
            # verify_di_admission above has already checked actual runtime pins, AST,
            # canonical process and every source-origin join, before this attribution.
            continue
        require(target is not None, 'Unresolved dynamic/name target: ' + site_id)
        if classification['load_stage'] == 'inert_body':
            require(site['enclosing_symbol'] != '<file>', 'Top-level boot dependency cannot be inert')
            require(all(edge.get(k) for k in ('seam_id', 'operation_id', 'admission_record_ids', 'proof')), 'Missing inert admission')
            require(proof_executor is trusted_execute and staged_composition is not None,
                    'Actual registered-entrypoint proof executor is pending; proof JSON cannot accept inert body')
            require(edge['target'] == target, 'Inert site/edge foreign target differs')
            requirements = derive_requirements(root, edge, current['sites'], classmap, staged_composition, runtime, role)
            if requirements and edge_id not in invoked_edges:
                proof_pointer = edge['proof']
                exact(proof_pointer, {'path', 'sha256'}, 'immutable proof pointer')
                proof_path = root / safe_relative(proof_pointer['path'])
                require(proof_path.is_file() and digest(proof_path.read_bytes()) == proof_pointer['sha256'], 'Inert proof missing/stale bytes')
                proof = json.loads(proof_path.read_bytes())
                require(proof.get('runner') == {'path': RUNNER.relative_to(ROOT).as_posix(), 'sha256': digest(RUNNER.read_bytes())},
                        'Only fixed trusted runner may prove admission')
                fingerprint = subject_fingerprint(current, classmap, packages, process_composition)
                proof_schema(proof, edge, fingerprint, requirements, records)
                observed = trusted_execute(root, staged_composition, runtime, role, requirements, php=php)
                require(observed['cases'] == proof['cases'], 'Stored proof differs from actual framework invocation')
                invoked_edges.add(edge_id)
            continue
        if kind == 'include':
            relative = safe_relative(target).as_posix()
            require(relative in current['php_files'] and classification['resolution'] == 'include', 'Unclosed include target')
            resolved = relative
        elif classification['resolution'] == 'alias':
            require(kind.removeprefix('declaration_') not in {'function_call', 'dynamic_function', 'literal_function_callback', 'constant'}
                    and site_id not in callback_companions,
                    'Class alias cannot resolve a function or constant')
            require(target in aliases, 'Unknown process alias')
            resolved = aliases[target]
            require(resolved in classmap or resolved in internal_symbols['classes'], 'Unclosed alias target')
        else:
            resolved = target
            base_kind = kind.removeprefix('declaration_')
            internal_kind = 'functions' if base_kind in {'function_call', 'dynamic_function', 'literal_function_callback'} or site_id in callback_companions else 'constants' if base_kind == 'constant' else 'classes'
            if classification['resolution'] == 'source':
                lookup = source_inventory['lookups'].get(site_id, {})
                if guarded_app:
                    require(target == 'app', 'Guarded helper identity differs')
                else:
                    require(internal_kind in {'functions', 'constants'}
                            and lookup.get('status') in {'same_file_function', 'same_file_prior_const'}
                            and lookup.get('selected') == target, 'Unproven source symbol availability: ' + target)
            elif classification['resolution'] == 'classmap':
                require(internal_kind == 'classes' and target in classmap, 'Unclosed classmap reference: ' + target)
            else:
                require(classification['resolution'] == 'internal' and target in internal_symbols[internal_kind],
                        'Unclosed internal reference: ' + target)
                if internal_kind in {'functions', 'constants'}:
                    lookup = source_inventory['lookups'].get(site_id, {})
                    require(lookup.get('status') == 'native' and lookup.get('selected') == target,
                            'Internal classification differs from authoritative symbol lookup')
        require(edge['target'] == resolved, 'Site/edge resolved target differs')
    require(used_edges == set(edges), 'Exact classified edge inventory required')
    return {'status': 'source_coverage_verified', 'php_files': len(current['php_files']),
            'sites': len(current['sites']), 'edges': len(used_edges),
            'inert_body': 'actual_route_console_verified' if staged_composition is not None else 'pending_actual_harness'}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('command', choices=['scan', 'verify', 'bundle'])
    parser.add_argument('--root', required=True)
    parser.add_argument('--coverage', required=True)
    parser.add_argument('--inputs')
    parser.add_argument('--php', default='target')
    parser.add_argument('--artifact', action='append')
    args = parser.parse_args()
    try:
        if args.command == 'bundle':
            require(args.artifact, 'Bundle requires independently verified artifact roots')
            profiles = {}
            for root in args.artifact:
                runtime, entry = bundle_entry(root)
                require(runtime not in profiles, 'Duplicate accepted bundle owner')
                profiles[runtime] = entry
            destination = local(args.coverage, exists=False)
            require(all(not destination.is_relative_to(local(root)) for root in args.artifact), 'Acceptance bundle must remain external to its artifacts')
            write_json(destination, {'schema_version': 1, 'profiles': profiles})
            print(json.dumps({'status': 'external_verified_bundle', 'profiles': len(profiles), 'path': str(destination), 'sha256': digest(destination.read_bytes())}))
        elif args.command == 'scan':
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

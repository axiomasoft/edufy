#!/usr/bin/env python3
"""Compile typed fragments with offline AST inspection, without product autoload/network/DB.

--allow-pending emits a structural draft; it never certifies A2 coverage or source closure.
"""
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys
import importlib.util

ROOT = Path(__file__).resolve().parents[2]
ROLES = {'http', 'worker', 'scheduler', 'console', 'realtime'}
COMMON = {'id', 'a1_ids', 'kind', 'processes', 'provider', 'target', 'source', 'disposition', 'capability', 'depends_on', 'reason', 'replacement_id'}
FIELDS = {
    'provider': {'registration_mode', 'deferred', 'when'}, 'binding': {'abstract', 'concrete', 'lifetime'},
    'config': {'path'}, 'route': {'action', 'uri', 'methods', 'path', 'middleware'},
    'middleware': {'class'}, 'command': {'class', 'signature', 'path'}, 'schedule': {'command', 'expression', 'callbacks'},
    'job': {'class'}, 'handler': {'event', 'event_semantics', 'class', 'method', 'callbacks'}, 'policy': {'model', 'class'},
    'ability': {'class', 'method'},
    'morph': {'class'}, 'fsm': {'model', 'definition'}, 'lifecycle': {'model', 'callbacks'},
    'settings': {'callbacks'}, 'attachment': {'callbacks'}, 'migration': {'path'},
    'package': {'name'}, 'alias': {'class'},
    'di_context': {'parameter', 'selector', 'lifetime', 'factory', 'target_source', 'registration_source'},
}
REQUIRED = {'provider': {'registration_mode'}, 'config': {'path'}, 'route': {'action', 'uri', 'methods'},
    'middleware': {'class'}, 'command': {'class'}, 'job': {'class'}, 'handler': {'event', 'provider'},
    'policy': {'model', 'class'}, 'ability': {'class', 'method', 'provider'}, 'morph': {'class'}, 'fsm': {'model'}, 'migration': {'path'},
    'package': {'name'}, 'alias': {'class'},
    'binding': {'abstract'}, 'settings': {'callbacks', 'provider'}, 'attachment': {'callbacks', 'provider'}, 'di_context': {'provider', 'parameter', 'selector', 'lifetime', 'factory', 'target_source', 'registration_source'}}
DISPOSITIONS = {'active', 'pending_capability', 'declaration_only', 'replaced'}
ACTIVE = {'active', 'pending_capability'}
_AST_METADATA = {}


def ast_metadata(root, path):
    """Parse declarations/registration roles offline; never execute product PHP."""
    data = local(root, path).read_bytes()
    key = (str(root), path, digest(data), digest((ROOT / 'scripts/hybrid/source-scan.php').read_bytes()),
           digest((ROOT / 'scripts/hybrid/source-di.php').read_bytes()))
    if key not in _AST_METADATA:
        scanner = ROOT / 'scripts/hybrid/source-scan.php'
        request = {'root': str(root), 'paths': [path], 'mode': 'declarations'}
        result = subprocess.run(['php', str(scanner)], input=canonical(request), capture_output=True)
        require(result.returncode == 0, 'Offline AST metadata failed: ' + result.stderr.decode(errors='replace'))
        _AST_METADATA[key] = json.loads(result.stdout)
    return _AST_METADATA[key]


def callable_method(root, class_name, method, resolve_class):
    def declaration(name):
        path = resolve_class(name)
        require(path is not None, 'Missing callable class declaration: ' + name)
        classes = ast_metadata(root, path)['classes']
        require(name in classes, 'Missing AST callable declaration: ' + name)
        return classes[name]
    target = declaration(class_name)
    require(target['kind'] == 'class' and not target['abstract'], 'Listener/ability target must be a concrete class')
    def lookup(name, wanted, seen):
        require(name not in seen, 'Cyclic callable inheritance/traits')
        current = declaration(name)
        if wanted in current['methods']:
            return current['methods'][wanted]
        seen = seen | {name}
        for alias in current['aliases']:
            if (alias['name'] or alias['method']) == wanted:
                candidates = [alias['trait']] if alias['trait'] else current['traits']
                matches = [value for trait in candidates if (value := lookup(trait, alias['method'], seen)) is not None]
                require(len(matches) == 1, 'Ambiguous trait callable alias')
                value = dict(matches[0])
                if alias['public'] is not None:
                    value['public'] = alias['public']
                return value
        matches = [value for trait in current['traits'] if (value := lookup(trait, wanted, seen)) is not None]
        require(len(matches) <= 1, 'Ambiguous trait callable method')
        if matches:
            return matches[0]
        return lookup(current['parent'], wanted, seen) if current['parent'] else None
    value = lookup(class_name, method.lower(), set())
    require(value is not None and value['public'] and not value['abstract'], 'Missing/non-public callable method: ' + class_name + '::' + method)

class CompositionError(ValueError):
    pass


def require(condition, message):
    if not condition:
        raise CompositionError(message)


def canonical(value):
    def check(item):
        require(not isinstance(item, float), 'Floats are forbidden in composition fingerprints')
        if isinstance(item, dict):
            require(all(isinstance(k, str) for k in item), 'JSON object keys must be strings')
            for val in item.values(): check(val)
        if isinstance(item, list):
            for val in item: check(val)
    check(value)
    return json.dumps(value, sort_keys=True, ensure_ascii=False, separators=(',', ':'), allow_nan=False).encode()


def digest(value):
    return hashlib.sha256(value).hexdigest()


def read(path):
    def pairs(items):
        result = {}
        for key, value in items:
            require(key not in result, f'Duplicate JSON key {key}: {path}')
            result[key] = value
        return result
    value = json.loads(path.read_text(), object_pairs_hook=pairs)
    canonical(value)
    return value


def write(path, value):
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(value, indent=2, ensure_ascii=False) + '\n')


def strings(value, label):
    require(isinstance(value, list) and all(isinstance(x, str) and x for x in value), label + ': string list required')
    require(len(value) == len(set(value)), label + ': duplicate value')
    return value


def exact(value, allowed, required, label):
    require(isinstance(value, dict), label + ': object required')
    require(not set(value) - allowed, label + ': unknown fields ' + ','.join(sorted(set(value) - allowed)))
    require(not required - set(value), label + ': required fields ' + ','.join(sorted(required - set(value))))


def local(root, value, directory=False):
    require(isinstance(value, str) and bool(value) and '\\' not in value and '\0' not in value, 'Invalid path')
    path = Path(value)
    require(not path.is_absolute() and all(p not in {'', '.', '..'} for p in value.split('/')), 'Unsafe path: ' + value)
    current = root
    for part in path.parts:
        current /= part
        require(not current.is_symlink(), 'Symlink not allowed: ' + value)
    require(current.is_dir() if directory else current.is_file(), 'Missing source: ' + value)
    return current


def source(root, value, label):
    exact(value, {'path', 'sha256', 'symbol', 'line'}, {'path', 'sha256'}, label)
    path = local(root, value['path'])
    require(isinstance(value['sha256'], str) and re.fullmatch('[a-f0-9]{64}', value['sha256']) is not None, label + ': invalid sha256')
    require(digest(path.read_bytes()) == value['sha256'], label + ': stale source hash ' + value['path'])
    if 'line' in value: require(type(value['line']) is int and value['line'] > 0, label + ': invalid line')
    if 'symbol' in value: require(isinstance(value['symbol'], str), label + ': invalid symbol')
    return path


def order_records(records):
    ordered, visiting, done = [], set(), set()
    def visit(key):
        require(key in records, 'Unknown record dependency: ' + key)
        require(key not in visiting, 'Record dependency cycle: ' + key)
        if key in done: return
        visiting.add(key)
        for dep in records[key]['depends_on']: visit(dep)
        visiting.remove(key)
        done.add(key)
        ordered.append(key)
    for key in records: visit(key)
    return ordered


def package_of(path, packages):
    for name in packages:
        if path.startswith('vendor/' + name + '/'):
            return name
    return None


def source_edges(root, owners, records, record_owners, strict):
    """Classification is a separately reviewed input; recompilation never invents acceptance."""
    path = root / 'architecture/composition/source-edges.json'
    if not path.exists():
        require(not strict, 'Source closure classification is pending')
        return {}, {runtime: 'pending' for runtime in owners}, None
    document = read(path)
    exact(document, {'schema_version', 'source_edges', 'source_edges_status', 'coverage'},
          {'schema_version', 'source_edges', 'source_edges_status'}, 'source edges input')
    require(type(document['schema_version']) is int and document['schema_version'] == 1, 'Source edge schema_version')
    edges, statuses = document['source_edges'], document['source_edges_status']
    require(isinstance(edges, dict) and isinstance(statuses, dict) and set(statuses) == set(owners), 'Exact source closure owner statuses required')
    require(all(value in {'pending', 'accepted'} for value in statuses.values()), 'Unknown source closure status')
    coverage = document.get('coverage')
    if coverage is not None:
        source(root, coverage, 'source edge coverage')
    require('accepted' not in statuses.values() or coverage is not None, 'Accepted source attribution requires immutable coverage input')
    for key, edge in edges.items():
        exact(edge, {'id', 'runtime', 'source', 'target', 'load_stage', 'seam_id', 'operation_id', 'admission_record_ids', 'proof', 'reason'},
              {'runtime', 'source', 'target', 'load_stage'}, 'source edge ' + key)
        require(edge.get('id', key) == key, 'Source edge ID mismatch')
        runtime = edge['runtime']
        require(runtime in owners, 'Unknown source edge owner')
        source(root, edge['source'], 'source edge ' + key)
        require(isinstance(edge['target'], str) and edge['target'], 'Source edge target required')
        require(edge['load_stage'] in {'declaration', 'boot', 'active_resolution', 'inert_body'}, 'Unknown source load stage')
        if edge['load_stage'] == 'inert_body':
            require(all(edge.get(field) for field in ['seam_id', 'operation_id', 'admission_record_ids', 'proof']), 'Inert edge requires named admission and proof')
            require(isinstance(edge['seam_id'], str) and isinstance(edge['operation_id'], str), 'Named seam/operation must be strings')
            ids = strings(edge['admission_record_ids'], 'inert admission IDs')
            source(root, edge['proof'], 'source admission proof')
            for record_id in ids:
                require(record_id in records and record_owners[record_id] in {'framework', 'kernel', runtime}, 'Foreign/unknown inert admission record')
                record = records[record_id]
                require(record['kind'] in {'route', 'command', 'job', 'handler', 'schedule', 'fsm', 'binding'}
                        and record['disposition'] == 'pending_capability' and record['capability'], 'Inert edge admission must be a pending executable operation')
    require(not strict or all(value == 'accepted' for value in statuses.values()), 'Source closure classification is pending')
    return edges, statuses, coverage


def declares(path, class_name):
    # Match declarations, never namespace prefixes or class-name occurrences in strings/comments.
    text = re.sub(r"/\*.*?\*/|//[^\n]*|\#(?!\[)[^\n]*|'(?:\\.|[^'\\])*'|\"(?:\\.|[^\"\\])*\"", "", path.read_text(), flags=re.S)
    namespace = re.search(r"^\s*namespace\s+([\w\\]+)\s*;", text, re.M)
    name = class_name.rsplit('\\', 1)[-1]
    return bool(namespace and namespace[1] + '\\' + name == class_name
                and re.search(r"^\s*(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+" + re.escape(name) + r"\b", text, re.M))


def class_resolver(root, packages, exports):
    mappings = []
    composer = read(root / 'composer.json')
    for prefix, paths in composer.get('autoload', {}).get('psr-4', {}).items():
        for path in paths if isinstance(paths, list) else [paths]:
            mappings.append((prefix, path.rstrip('/') + '/'))
    for name, package in packages.items():
        if package['availability'] != 'installed' or package['lock_group'] != 'packages': continue
        document = read(local(root, 'vendor/' + name + '/composer.json'))
        for prefix, paths in document.get('autoload', {}).get('psr-4', {}).items():
            for path in paths if isinstance(paths, list) else [paths]:
                mappings.append((prefix, 'vendor/' + name + '/' + path.strip('/') + '/'))
    cache = {}
    def resolve(class_name):
        if class_name in cache: return cache[class_name]
        candidates = [exports[class_name]] if class_name in exports else []
        for prefix, base in sorted(mappings, key=lambda item: -len(item[0])):
            if class_name not in exports and class_name.startswith(prefix):
                candidates.append(base + class_name[len(prefix):].replace('\\', '/') + '.php')
        result = None
        for candidate in candidates:
            try: path = local(root, candidate)
            except CompositionError: continue
            if declares(path, class_name):
                result = candidate
                break
        cache[class_name] = result
        return result
    return resolve


def validate_fragment(root, fragment, profile, packages, known_modules, capabilities, exported_classes, resolve_class):
    exact(fragment, {'schema_version', 'runtime', 'modules', 'records', 'capabilities'}, {'schema_version', 'runtime', 'modules', 'records'}, 'fragment')
    require(type(fragment['schema_version']) is int and fragment['schema_version'] == 1, 'Fragment schema_version')
    runtime = fragment['runtime']
    shared = runtime in {'framework', 'kernel'}
    require(fragment['modules'] == ([] if shared else profile['modules']), 'Fragment modules differ from canonical owner: ' + runtime)
    allowed_roles = ROLES if shared else set(profile['process_roles'])
    require(isinstance(fragment['records'], list), 'Fragment records must be a list')
    for record in fragment['records']:
        require(isinstance(record, dict), 'Record must be object')
        kind = record.get('kind')
        require(isinstance(kind, str) and kind in FIELDS, 'Unknown record kind: ' + str(kind))
        exact(record, COMMON | FIELDS[kind], {'id', 'a1_ids', 'kind', 'processes', 'target', 'source', 'disposition', 'capability', 'depends_on'} | REQUIRED.get(kind, set()), 'record')
        require(isinstance(record['id'], str) and re.fullmatch('[A-Za-z0-9_.:-]+', record['id']) is not None, 'Invalid record id')
        require(isinstance(record['target'], str) and record['target'], 'Record target required')
        strings(record['a1_ids'], 'a1_ids')
        roles = strings(record['processes'], 'processes')
        require(set(roles) <= allowed_roles and roles, 'Unknown/empty process role: ' + record['id'])
        strings(record['depends_on'], 'depends_on')
        require(isinstance(record['disposition'], str) and record['disposition'] in DISPOSITIONS, 'Unknown disposition')
        for key in {'reason', 'replacement_id'} & set(record):
            require(isinstance(record[key], str) and record[key], 'Nonempty string required: ' + key)
        require(record['capability'] is None or isinstance(record['capability'], str), 'Capability must be ID or null')
        if record['capability'] is not None:
            require(record['capability'] in capabilities, 'Unknown capability: ' + record['capability'])
        if record['disposition'] == 'pending_capability':
            require(bool(record['capability']), 'Pending operation requires capability')
            require(kind in {'route', 'command', 'job', 'handler', 'schedule', 'fsm', 'binding', 'di_context'}, 'Pending declaration cannot hide provider/config loading')
            if kind == 'binding':
                require({'abstract', 'concrete', 'lifetime', 'provider'} <= set(record), 'Pending binding needs exact factory/provider/lifetime')
                require(record['lifetime'] in {'bind', 'singleton', 'scoped'}, 'Invalid pending binding lifetime')
        if record['disposition'] == 'replaced':
            require(isinstance(record.get('replacement_id'), str), 'Replacement record ID required')
        path = source(root, record['source'], record['id']).relative_to(root).as_posix()
        owner_match = re.match(r'Modules/([^/]+)/', path)
        if owner_match:
            require(not shared and owner_match[1] in profile['modules'], 'Foreign owner source: ' + path)
        package = package_of(path, packages)
        if path.startswith('vendor/'):
            require(package is not None, 'Unknown package source: ' + path)
            require(shared and set(packages[package]['consumer_profiles']) == set(known_modules)
                    or not shared and runtime in packages[package]['consumer_profiles'], 'Forbidden package consumer: ' + runtime + '/' + str(package))
            require(packages[package]['availability'] == 'installed' and packages[package]['lock_group'] == 'packages', 'Unavailable/dev package activation')
        if shared:
            require(path.startswith(('vendor/', 'app/Runtime/', 'bootstrap/', 'config/', 'routes/', 'packages/kernel/')), 'Invalid shared technical source: ' + path)
        else:
            require(owner_match is not None or package is not None, 'Owner fragment needs local owner/package source: ' + path)
        for key in FIELDS[kind] - {'callbacks', 'methods', 'middleware', 'deferred', 'when', 'factory', 'target_source', 'registration_source'}:
            if key in record:
                require(isinstance(record[key], str), record['id'] + ': string field required: ' + key)
        for key in {'methods', 'middleware', 'when', 'deferred'} & set(record): strings(record[key], key)
        if kind == 'provider':
            require(record['registration_mode'] in {'base', 'configured', 'boot', 'nested'}, 'Invalid provider registration_mode')
        if kind == 'route':
            require(not record['uri'].startswith('/'), 'Route URI must be normalized without leading slash')
            require(set(record['methods']) <= {'GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'} and record['methods'], 'Unknown HTTP method')
        if 'path' in record:
            relative = record['path']
            local(root, relative, directory=kind == 'migration')
            if not shared and relative.startswith('Modules/'):
                require(relative.split('/')[1] in profile['modules'], 'Foreign owner path')
            if shared:
                require(relative.startswith(('vendor/', 'app/Runtime/', 'bootstrap/', 'config/', 'routes/', 'packages/kernel/')), 'Foreign technical path')
            else:
                require(relative.startswith(tuple('Modules/' + module + '/' for module in profile['modules']))
                        or package_of(relative, packages) == package and package is not None, 'Foreign owner path')
            if kind != 'migration': require(relative == record['source']['path'], 'Record source/path mismatch')
        if kind == 'package':
            name = record['name']
            require(name in packages and packages[name]['availability'] == 'installed', 'Missing package cannot activate')
            require(shared and set(packages[name]['consumer_profiles']) == set(known_modules)
                    or not shared and runtime in packages[name]['consumer_profiles'], 'Forbidden package consumer')
        if 'callbacks' in record:
            require(isinstance(record['callbacks'], dict), 'Callbacks must be named object')
            require(all(isinstance(name, str) and name for name in record['callbacks']), 'Callback names must be nonempty strings')
            if kind == 'attachment': require(set(record['callbacks']) == {'visibility', 'archive_policy', 'named_file_references'}, 'Attachment callback set differs from registrar')
            if kind == 'settings':
                expected = {'authorize'} if record['target'].startswith('scope:') else {'parents'} if record['target'].startswith('parents:') else set()
                require(expected and set(record['callbacks']) == expected, 'Settings callback set differs from registrar')
            if kind == 'handler':
                require(set(record['callbacks']) == {'listener'} and record['callbacks']['listener'] is not None,
                        'Handler needs exact real listener callback')
            for callback in record['callbacks'].values():
                if callback is not None:
                    exact(callback, {'path', 'line', 'sha256'}, {'path', 'line', 'sha256'}, 'callback')
                    source(root, callback, record['id'] + ' callback')
                    require(callback['line'] <= len(local(root, callback['path']).read_text().splitlines()), 'Callback line outside source')
                    require(callback['path'] == path, 'Callback must stay in registering owner source')
        if kind == 'di_context':
            require(not shared, 'di_context requires exact owning runtime')
            try: di_api().validate_context_record(root, record)
            except ValueError as error: raise CompositionError(str(error)) from error
        class_fields = {'class', 'model', 'provider', 'concrete', 'action', 'event'} & set(record)
        if kind == 'handler':
            require(('class' in record) != ('callbacks' in record), 'Handler needs real class or closure listener, never both')
            require('method' not in record or 'class' in record, 'Method requires actual class listener')
            require(record.get('event_semantics', 'class') in {'class', 'symbolic'}, 'Unknown event semantics')
            if record.get('event_semantics') == 'symbolic':
                require(bool(record['event']), 'Empty symbolic event identifier')
                require(record['event'] in ast_metadata(root, path)['symbolic_events'].get(path, []),
                        'Symbolic event needs exact AST Event::listen literal registration witness')
                class_fields.discard('event')
        if kind in {'provider', 'di_context'}: class_fields.add('target')
        if kind == 'di_context': class_fields.discard('provider')
        if kind != 'binding' and 'abstract' in record and '\\' in record['abstract']: class_fields.add('abstract')
        require(all(isinstance(record[key], str) and record[key] for key in class_fields), 'Class fields must be nonempty strings')
        class_values = [record[key].split('@')[0] for key in class_fields]
        class_values += [value for key in ('deferred', 'when') for value in record.get(key, []) if '\\' in value]
        for class_name in class_values:
            require(isinstance(class_name, str) and re.fullmatch(r'[A-Za-z_]\w*(?:\\[A-Za-z_]\w*)+', class_name), 'Invalid executable class: ' + str(class_name))
            namespace = class_name.split('\\')[0]
            if namespace in {m for modules in known_modules.values() for m in modules}:
                require(class_name in exported_classes.get(runtime, set())
                        or not shared and namespace in profile['modules'], 'Foreign executable class: ' + class_name)
            declaration = resolve_class(class_name)
            require(declaration is not None, 'Missing actual class declaration: ' + class_name)
            if kind == 'provider' and class_name == record['target']:
                require(record.get('provider', record['target']) == record['target'], 'Provider target/provider mismatch: ' + record['id'])
                require(declaration == path, 'Provider declaration/source mismatch: ' + record['id'])
            class_package = package_of(declaration, packages)
            admitted = class_name in exported_classes.get(runtime, set())
            admitted |= not shared and any(declaration.startswith('Modules/' + module + '/') for module in profile['modules'])
            admitted |= declaration.startswith('app/Runtime/')
            if class_package is not None:
                admitted |= (shared and set(packages[class_package]['consumer_profiles']) == set(known_modules)
                             or not shared and runtime in packages[class_package]['consumer_profiles'])
            require(admitted, 'Foreign executable class: ' + class_name)
        if kind == 'ability' or kind == 'handler' and 'class' in record:
            callable_method(root, record['class'], record.get('method', 'handle'), resolve_class)


def di_api():
    if 'edufy_source_di' not in sys.modules:
        spec = importlib.util.spec_from_file_location('edufy_source_di', ROOT / 'scripts/hybrid/source-di.py')
        module = importlib.util.module_from_spec(spec)
        sys.modules['edufy_source_di'] = module
        spec.loader.exec_module(module)
    return sys.modules['edufy_source_di']


_DI_INPUT_CACHE = {}

def _di_inputs(root, profiles, records=None):
    api = di_api()
    recipe_file = root / api.RECIPE_PATH
    recipes = read(recipe_file)
    technical_paths = sorted({row['source']['path'] for row in recipes['recipes']} |
                             set(api._GUARD_SOURCE_HASHES) | set(api.ESSENTIAL_SOURCE_PATHS))
    for record in (records or {}).values():
        if record['kind'] in {'binding', 'alias'}:
            technical_paths.append(record['source']['path'])
        if record['kind'] == 'di_context':
            technical_paths.extend([record['target_source']['path'], record['factory']['source']['path'], record['registration_source']['path']])
    technical_paths = sorted(set(technical_paths))
    key = digest(canonical({'files': {path: digest(local(root, path).read_bytes()) for path in technical_paths},
                           'scanner': digest((ROOT / 'scripts/hybrid/source-scan.php').read_bytes()),
                           'leaf': digest((ROOT / 'scripts/hybrid/source-di.php').read_bytes()), 'recipes': recipes, 'records': records or {}}))
    if key not in _DI_INPUT_CACHE:
        analysis = api.scan_inputs(root, technical_paths, records=records)
        api.validate_recipes(recipes, analysis)
        require(len(recipes['recipes']) == 18, 'Exact18 actual technical DI recipes required')
        _DI_INPUT_CACHE[key] = analysis
    return recipes, _DI_INPUT_CACHE[key], digest(recipe_file.read_bytes())


def compile_structure_inputs(root=ROOT, strict=True, *, di_subject=None):
    manifests = root / 'architecture/manifests'
    profiles = read(manifests / 'profiles.json')['profiles']
    module_doc = read(manifests / 'modules.json')['modules']
    packages = {p['id']: p for p in read(manifests / 'packages.json')['packages']}
    owners = {p['id']: p['modules'] for p in profiles}
    require(len(owners) == len(profiles), 'Duplicate profile')
    modules = [m for p in profiles for m in p['modules']]
    require(len(modules) == len(set(modules)) and set(modules) == {m['name'] for m in module_doc}, 'Modules must have exactly one owner')
    fragments = [read(root / 'architecture/composition' / (key + '.json')) for key in ['framework', 'kernel', *owners]]
    kernel_entries = read(manifests / 'kernel.json')['files']
    kernel_classes = {entry['class'] for entry in kernel_entries}
    exports = {entry['class']: entry['source']['path'] for entry in kernel_entries}
    for entry in kernel_entries: source(root, entry['source'], 'kernel export')
    exported_classes = {owner: set(kernel_classes) for owner in ['framework', 'kernel', *owners]}
    for contract in read(manifests / 'contracts.json').get('contracts', []):
        source(root, contract['source'], 'contract export')
        exports[contract['class']] = contract['source']['path']
        for consumer in contract['consumers']:
            require(consumer in owners, 'Unknown contract consumer: ' + consumer)
            exported_classes[consumer].add(contract['class'])
    expected_fragments = {'framework', 'kernel', *owners}
    require({f['runtime'] for f in fragments} == expected_fragments, 'Fragment runtime mismatch')
    capabilities = {}
    for fragment in fragments:
        for key, entry in fragment.get('capabilities', {}).items():
            exact(entry, {'available', 'owner', 'reason'}, {'available', 'owner', 'reason'}, 'capability')
            require(type(entry['available']) is bool and isinstance(entry['reason'], str) and entry['reason'], 'Invalid capability')
            require(entry['owner'] in owners, 'Capability needs canonical owner')
            require(key not in capabilities, 'Duplicate capability ' + key)
            capabilities[key] = entry
    resolve_class = class_resolver(root, packages, exports)
    records, record_owners = {}, {}
    for fragment in fragments:
        runtime = fragment['runtime']
        profile = next((p for p in profiles if p['id'] == runtime), None)
        validate_fragment(root, fragment, profile, packages, owners, capabilities, exported_classes, resolve_class)
        for record in fragment['records']:
            require(record['id'] not in records, 'Duplicate record ID: ' + record['id'])
            records[record['id']] = record
            record_owners[record['id']] = runtime
    order = order_records(records)
    for record in records.values():
        if record['disposition'] == 'replaced':
            replacement = record['replacement_id']
            require(replacement in records, 'Unknown replacement record')
            require(replacement != record['id'], 'Self replacement record')
            require(record_owners[replacement] in {'framework', 'kernel', record_owners[record['id']]}, 'Foreign replacement record')
            require(records[replacement]['kind'] == record['kind'] and records[replacement]['disposition'] in ACTIVE, 'Invalid replacement record kind/disposition')
            require(set(record['processes']) <= set(records[replacement]['processes']), 'Replacement absent from process')
            # Replacement is an ordering edge too: reject cycles involving depends_on.
            replacement_graph = {key: dict(value, depends_on=value['depends_on'] + ([value['replacement_id']] if value['disposition'] == 'replaced' else [])) for key, value in records.items()}
            order_records(replacement_graph)
    data = read(manifests / 'data-ownership.json')
    compiled_profiles = {}
    for profile in profiles:
        runtime = profile['id']
        selected = [key for key in order if record_owners[key] in {'framework', 'kernel', runtime}]
        selected_set = set(selected)
        for key in selected:
            require(set(records[key]['depends_on']) <= selected_set, 'Foreign record dependency: ' + key)
        processes = {}
        for role in profile['process_roles']:
            ids = [key for key in selected if role in records[key]['processes']]
            for key in ids:
                require(set(records[key]['depends_on']) <= set(ids), 'Dependency absent from process: ' + key + '/' + role)
            active = [records[key] for key in ids if records[key]['disposition'] in ACTIVE]
            package_names = {record['name'] for record in active if record['kind'] == 'package'}
            for record in active:
                package = package_of(record['source']['path'], packages)
                require(package is None or package in package_names, 'Package source activated without package record: ' + record['id'])
                require(all(records[dep]['disposition'] in ACTIVE for dep in record['depends_on']), 'Active record depends on inactive declaration')
            aliases = {}
            for record in active:
                if record['kind'] == 'alias':
                    require(record['target'] not in aliases, 'Duplicate alias')
                    aliases[record['target']] = record['class']
            process = {'providers': [r['target'] for r in active if r['kind'] == 'provider'],
                'packages': [r['name'] for r in active if r['kind'] == 'package'], 'aliases': aliases,
                'config': [r['path'] for r in active if r['kind'] == 'config'], 'records': ids,
                'migration_paths': [r['path'] for r in active if r['kind'] == 'migration']}
            for key in ['providers', 'packages', 'config', 'migration_paths']: strings(process[key], runtime + '/' + role + '/' + key)
            # Target lookup is exact, including declarations retained for denied registration attempts.
            seen = set()
            for record in [records[key] for key in selected]:
                key = (record['kind'], record['target'])
                require(key not in seen or record['kind'] in {'config', 'migration', 'package', 'binding', 'di_context'}, 'Ambiguous target in owner composition: ' + str(key))
                seen.add(key)
            processes[role] = process
        models = set()
        for obj in data['objects']:
            for model in obj.get('models', []):
                path = model['path']
                if any(path.startswith('Modules/' + module + '/') for module in profile['modules']):
                    # A1 scanner serialized token separators twice; normalize to executable FQN.
                    class_name = re.sub(r'\\+', lambda _: '\\', model['class'])
                    require(class_name.split('\\')[0] in profile['modules'], 'Foreign model class in owner inventory')
                    text = local(root, path).read_text()
                    namespace = re.search(r'^namespace\s+([\w\\]+)\s*;', text, re.M)
                    declaration = re.search(r'\bclass\s+(\w+)', text)
                    require(namespace and declaration and namespace[1] + '\\' + declaration[1] == class_name, 'Model FQN differs from actual source: ' + path)
                    models.add(class_name)
        compiled_profiles[runtime] = {'modules': profile['modules'], 'models': sorted(models), 'processes': processes}
    try:
        recipes, di_analysis, recipe_hash = _di_inputs(root, compiled_profiles, records)
        for runtime, profile in compiled_profiles.items():
            subject_analysis = di_analysis
            if di_subject is not None and di_subject[2] == runtime:
                subject_root, subject_analysis, _ = di_subject
                di_api().validate_audit(subject_analysis)
                require(all(digest(local(subject_root, path).read_bytes()) == hash_value for path, hash_value in subject_analysis['di']['files'].items()), 'DI staged structural source bytes differ')
                di_api().validate_recipes(recipes, subject_analysis)
            for role, process in profile['processes'].items():
                selected = {'runtime': runtime, 'role': role, 'process': process,
                            'records': {key: records[key] for key in process['records']}}
                policy = di_api().derive_role_policy(subject_analysis, selected, recipes)
                process['di_admission'] = {'schema_version': 1,
                    'audit': {'path': 'runtime/di-admission.json', 'sha256': digest(di_api().audit_bytes(subject_analysis['di']))},
                    'policy_sha256': digest(canonical(policy)), 'recipes_sha256': recipe_hash}
                pairs = set()
                for row in selected['records'].values():
                    if row['kind'] == 'di_context':
                        pair = (row['target'], row['parameter'])
                        require(pair not in pairs, 'Duplicate di_context target/parameter for runtime/role')
                        pairs.add(pair)
                        di_api().validate_context_record(root, row, selected, subject_analysis)
    except (ValueError, KeyError, TypeError) as error:
        raise CompositionError('DI structural input failed: ' + str(error)) from error
    a1 = read(manifests / 'registrations.json')['registrations']
    inventory = {item['id']: item for item in a1}
    attributed = {}
    for record in records.values():
        for key in record['a1_ids']:
            require(key in inventory, 'Unknown A1 registration ID: ' + key)
            attributed.setdefault(key, []).append(record['id'])
    activation = {}
    for key, item in inventory.items():
        targets = attributed.get(key, [])
        activation[key] = {'source': item['source'], 'category': item['category'], 'owner': item['owner_service'],
            'target_ids': targets, 'dispositions': sorted({records[t]['disposition'] for t in targets}),
            'roles': sorted({role for t in targets for role in records[t]['processes']}),
            'status': 'attributed' if targets else 'pending_attribution',
            'reason': 'Historical A1 source; executable targets have independent current hashes.' if targets else 'Owner attribution and runtime witness required.'}
    pending = [key for key, entry in activation.items() if entry['status'] != 'attributed']
    if strict: require(not pending, f'A1 registration coverage incomplete: {len(pending)}/{len(inventory)}')
    edges, edge_statuses, edge_coverage = source_edges(root, owners, records, record_owners, strict)
    output = {'schema_version': 1, 'catalog_version': 1, 'authority': 'compiled_explicit_composition',
        'status': 'structure_only_pending_runtime_and_source_closure', 'profiles': compiled_profiles, 'records': records,
        'capabilities': capabilities, 'source_edges': edges, 'source_edges_status': edge_statuses,
        'source_edges_coverage': edge_coverage}
    return {'composition': output, 'activation': {'schema_version': 1, 'authority': 'historical_registration_to_current_target', 'registrations': activation},
        'capabilities': {'schema_version': 1, 'capabilities': capabilities}}, {'profiles': len(profiles), 'modules': len(modules),
        'process_pairs': sum(len(p['processes']) for p in compiled_profiles.values()), 'records': len(records), 'a1_total': len(inventory),
        'a1_attributed': len(attributed), 'a1_pending': len(pending), 'source_closure': 'accepted' if all(s == 'accepted' for s in edge_statuses.values()) else 'pending', 'runtime_trace': 'not_run'}


def compile_documents(root=ROOT, strict=True):
    documents, report = compile_structure_inputs(root, strict)
    output = documents['composition']
    if any(status == 'accepted' for status in output['source_edges_status'].values()):
        from artifacts import source_coverage_api
        try:
            source_coverage_api().verify_accepted_bundle(root, output['source_edges_coverage'], output['source_edges_status'], output)
        except (ValueError, OSError, KeyError) as error:
            raise CompositionError('Accepted staged source gate failed: ' + str(error)) from error
    return documents, report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--write', action='store_true')
    parser.add_argument('--allow-pending', action='store_true')
    args = parser.parse_args()
    try:
        documents, report = compile_documents(strict=not args.allow_pending)
        if args.write:
            for name, document in documents.items(): write(ROOT / 'architecture/manifests' / (name + '.json'), document)
        else:
            for name, document in documents.items():
                require(read(ROOT / 'architecture/manifests' / (name + '.json')) == document, 'Compiled manifest stale: ' + name)
        print(json.dumps(report, sort_keys=True))
    except (CompositionError, OSError, json.JSONDecodeError) as exception:
        print(str(exception), file=sys.stderr)
        return 1
    return 0

if __name__ == '__main__':
    sys.exit(main())

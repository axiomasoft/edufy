"""Closed DI source consumer. Authority is a fresh, private source-coverage context."""
import json
from pathlib import Path
from dataclasses import dataclass
import subprocess
import weakref

from artifacts import ROOT, canonical, digest, require, safe_relative, file_inventory

RECIPE_PATH = 'architecture/composition/runtime-di-bindings.json'
AUDIT_PATH = 'runtime/di-admission.json'
BASE_PROVIDERS = {'Illuminate\\Foundation\\Application', 'App\\Runtime\\RuntimeApplication'}
INERT_BUILTINS = {'Attribute', 'SensitiveParameter', 'Deprecated', 'Override', 'ReturnTypeWillChange', 'AllowDynamicProperties'}
# Finite field metadata declarations, never namespace grants. Fresh declaration checks
# below prove no inheritance, interfaces, traits or executable methods beyond __construct.
FIELD_METADATA = {
    'Illuminate\\Database\\Eloquent\\Attributes\\Table': 'vendor/laravel/framework/src/Illuminate/Database/Eloquent/Attributes/Table.php',
    'Platform\\Contracts\\PersonalData': 'packages/kernel/src/Platform/Contracts/PersonalData.php',
}
FIELD_METADATA_SOURCE_HASHES = {'Illuminate\\Database\\Eloquent\\Attributes\\Table': '8c413956cc7d3affc6d131078fb186b9372fd6aaea75f9b848be41b395ac911d', 'Platform\\Contracts\\PersonalData': '51ad7c4201d7a543127d62877e0c5bc1802a695804199bea67344be9b44b045e'}
_GUARD_SOURCE_HASHES = {'app/Runtime/BindingAdmission.php': 'b772f8bd33df5900d6d9d8449987a9621b3744b07eff1ed4738be80ae15a5bba',
 'app/Runtime/ContextualAdmission.php': 'aab8e6d65e3833606a53f8feeeb087f7bd09aed6d01fce26be5319139e9c3f6b',
 'app/Runtime/RegistrationScope.php': 'fe7461fc83bb8d755fcdc4dff679a59edacfd84506d18fc1e222162d82357e3b',
 'app/Runtime/RuntimeApplication.php': 'f5397c410adc11cd5dd55bb53b286fce5d7bd2e2f7aa918b0f0ea316f18e1bd1',
 'app/Runtime/SourceDIAdmission.php': 'dcbef54a6c6b34292bfc42f5655e79f686a9f4e013ca057184b1fc34e47fa347',
 'vendor/laravel/framework/src/Illuminate/Container/Container.php': '8bbfbc5955205f817106077355a493952e685bc376653236a7188f20ff634ea8'}
_CONTEXT_KEY = object()
_ISSUED_CONTEXTS = weakref.WeakKeyDictionary()
TECHNICAL_RECIPES = {'di.base.recipe.01': {'abstract': 'Illuminate\\Foundation\\Mix',
                       'api': 'singleton',
                       'concrete': 'Illuminate\\Foundation\\Mix',
                       'concrete_kind': 'class',
                       'enclosing_symbol': 'Illuminate\\Foundation\\Application::registerBaseBindings',
                       'lifetime': 'shared',
                       'phase': 'base_bindings',
                       'provider': 'Illuminate\\Foundation\\Application',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.02': {'abstract': 'Illuminate\\Foundation\\PackageManifest',
                       'api': 'singleton',
                       'concrete': None,
                       'concrete_kind': 'closure',
                       'enclosing_symbol': 'Illuminate\\Foundation\\Application::registerBaseBindings',
                       'lifetime': 'shared',
                       'phase': 'base_bindings',
                       'provider': 'Illuminate\\Foundation\\Application',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.03': {'abstract': 'events',
                       'api': 'singleton',
                       'concrete': None,
                       'concrete_kind': 'closure',
                       'enclosing_symbol': 'Illuminate\\Events\\EventServiceProvider::register',
                       'lifetime': 'shared',
                       'phase': 'provider_register',
                       'provider': 'framework.provider.Events.EventServiceProvider',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.04': {'abstract': 'log',
                       'api': 'singleton',
                       'concrete': None,
                       'concrete_kind': 'closure',
                       'enclosing_symbol': 'Illuminate\\Log\\LogServiceProvider::register',
                       'lifetime': 'shared',
                       'phase': 'provider_register',
                       'provider': 'framework.provider.Log.LogServiceProvider',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.05': {'abstract': 'Illuminate\\Log\\Context\\Repository',
                       'api': 'scoped',
                       'concrete': 'Illuminate\\Log\\Context\\Repository',
                       'concrete_kind': 'class',
                       'enclosing_symbol': 'Illuminate\\Log\\Context\\ContextServiceProvider::register',
                       'lifetime': 'scoped',
                       'phase': 'provider_register',
                       'provider': 'framework.provider.Log.Context.ContextServiceProvider',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.06': {'abstract': 'Illuminate\\Contracts\\Log\\ContextLogProcessor',
                       'api': 'bind',
                       'concrete': None,
                       'concrete_kind': 'closure',
                       'enclosing_symbol': 'Illuminate\\Log\\Context\\ContextServiceProvider::register',
                       'lifetime': 'transient',
                       'phase': 'provider_register',
                       'provider': 'framework.provider.Log.Context.ContextServiceProvider',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.07': {'abstract': 'router',
                       'api': 'singleton',
                       'concrete': None,
                       'concrete_kind': 'closure',
                       'enclosing_symbol': 'Illuminate\\Routing\\RoutingServiceProvider::registerRouter',
                       'lifetime': 'shared',
                       'phase': 'provider_register',
                       'provider': 'framework.provider.Routing.RoutingServiceProvider',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.08': {'abstract': 'url',
                       'api': 'singleton',
                       'concrete': None,
                       'concrete_kind': 'closure',
                       'enclosing_symbol': 'Illuminate\\Routing\\RoutingServiceProvider::registerUrlGenerator',
                       'lifetime': 'shared',
                       'phase': 'provider_register',
                       'provider': 'framework.provider.Routing.RoutingServiceProvider',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.09': {'abstract': 'redirect',
                       'api': 'singleton',
                       'concrete': None,
                       'concrete_kind': 'closure',
                       'enclosing_symbol': 'Illuminate\\Routing\\RoutingServiceProvider::registerRedirector',
                       'lifetime': 'shared',
                       'phase': 'provider_register',
                       'provider': 'framework.provider.Routing.RoutingServiceProvider',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.10': {'abstract': 'Psr\\Http\\Message\\ServerRequestInterface',
                       'api': 'bind',
                       'concrete': None,
                       'concrete_kind': 'closure',
                       'enclosing_symbol': 'Illuminate\\Routing\\RoutingServiceProvider::registerPsrRequest',
                       'lifetime': 'transient',
                       'phase': 'provider_register',
                       'provider': 'framework.provider.Routing.RoutingServiceProvider',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.11': {'abstract': 'Psr\\Http\\Message\\ResponseInterface',
                       'api': 'bind',
                       'concrete': None,
                       'concrete_kind': 'closure',
                       'enclosing_symbol': 'Illuminate\\Routing\\RoutingServiceProvider::registerPsrResponse',
                       'lifetime': 'transient',
                       'phase': 'provider_register',
                       'provider': 'framework.provider.Routing.RoutingServiceProvider',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.12': {'abstract': 'Illuminate\\Contracts\\Routing\\ResponseFactory',
                       'api': 'singleton',
                       'concrete': None,
                       'concrete_kind': 'closure',
                       'enclosing_symbol': 'Illuminate\\Routing\\RoutingServiceProvider::registerResponseFactory',
                       'lifetime': 'shared',
                       'phase': 'provider_register',
                       'provider': 'framework.provider.Routing.RoutingServiceProvider',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.13': {'abstract': 'Illuminate\\Routing\\Contracts\\CallableDispatcher',
                       'api': 'singleton',
                       'concrete': None,
                       'concrete_kind': 'closure',
                       'enclosing_symbol': 'Illuminate\\Routing\\RoutingServiceProvider::registerCallableDispatcher',
                       'lifetime': 'shared',
                       'phase': 'provider_register',
                       'provider': 'framework.provider.Routing.RoutingServiceProvider',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.14': {'abstract': 'Illuminate\\Routing\\Contracts\\ControllerDispatcher',
                       'api': 'singleton',
                       'concrete': None,
                       'concrete_kind': 'closure',
                       'enclosing_symbol': 'Illuminate\\Routing\\RoutingServiceProvider::registerControllerDispatcher',
                       'lifetime': 'shared',
                       'phase': 'provider_register',
                       'provider': 'framework.provider.Routing.RoutingServiceProvider',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.15': {'abstract': 'Illuminate\\Foundation\\PackageManifest',
                       'api': 'singleton',
                       'concrete': None,
                       'concrete_kind': 'closure',
                       'enclosing_symbol': 'App\\Runtime\\RuntimeApplication::__construct',
                       'lifetime': 'shared',
                       'phase': 'runtime_init',
                       'provider': 'App\\Runtime\\RuntimeApplication',
                       'replaces': 'di.base.recipe.02',
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.16': {'abstract': 'router',
                       'api': 'singleton',
                       'concrete': None,
                       'concrete_kind': 'closure',
                       'enclosing_symbol': 'App\\Runtime\\RuntimeApplication::__construct',
                       'lifetime': 'shared',
                       'phase': 'runtime_init',
                       'provider': 'App\\Runtime\\RuntimeApplication',
                       'replaces': 'di.base.recipe.07',
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.17': {'abstract': 'Illuminate\\Foundation\\Bootstrap\\LoadConfiguration',
                       'api': 'bind',
                       'concrete': 'App\\Runtime\\LoadRuntimeConfiguration',
                       'concrete_kind': 'class',
                       'enclosing_symbol': 'App\\Runtime\\RuntimeApplication::__construct',
                       'lifetime': 'transient',
                       'phase': 'runtime_init',
                       'provider': 'App\\Runtime\\RuntimeApplication',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']},
 'di.base.recipe.18': {'abstract': 'App\\Runtime\\Auth\\PrincipalResolver',
                       'api': 'singleton',
                       'concrete': 'App\\Runtime\\Auth\\UnavailablePrincipalResolver',
                       'concrete_kind': 'class',
                       'enclosing_symbol': 'App\\Runtime\\RuntimeApplication::__construct',
                       'lifetime': 'shared',
                       'phase': 'runtime_init',
                       'provider': 'App\\Runtime\\RuntimeApplication',
                       'replaces': None,
                       'roles': ['console', 'http', 'realtime', 'scheduler', 'worker']}}


def audit_bytes(audit):
    # Matches the immutable artifact writer's canonical JSON + one newline.
    return canonical(audit) + b'\n'


def exact(value, keys, name):
    require(isinstance(value, dict) and set(value) == set(keys), 'Invalid DI ' + name + ' fields')


def _schema(value, name):
    """Execute the closed tooling schemas without introducing a Python dependency."""
    import re
    schema = json.loads((ROOT / 'scripts/hybrid' / name).read_text())
    def check(item, rule, label):
        if 'anyOf' in rule:
            for alternative in rule['anyOf']:
                try:
                    check(item, alternative, label)
                    return
                except ValueError:
                    pass
            require(False, 'Invalid DI schema alternatives: ' + label)
        if 'const' in rule:
            require(type(item) is type(rule['const']) and item == rule['const'], 'Invalid DI schema constant: ' + label)
        if 'enum' in rule:
            require(any(type(item) is type(choice) and item == choice for choice in rule['enum']), 'Invalid DI schema enum: ' + label)
        kind = rule.get('type')
        if kind is not None:
            kinds = [kind] if isinstance(kind, str) else kind
            valid = {'object': isinstance(item, dict), 'array': isinstance(item, list), 'string': isinstance(item, str),
                     'integer': type(item) is int, 'boolean': type(item) is bool, 'null': item is None}
            require(any(valid.get(kind, False) for kind in kinds), 'Invalid DI schema type: ' + label)
        if isinstance(item, dict):
            props = rule.get('properties', {})
            require(set(rule.get('required', [])) <= set(item), 'Invalid DI schema required fields: ' + label)
            additional = rule.get('additionalProperties', True)
            if additional is False:
                require(set(item) <= set(props), 'Invalid DI schema unknown fields: ' + label)
            for key, val in item.items():
                if 'propertyNames' in rule:
                    check(key, rule['propertyNames'], label + ' key')
                child = props.get(key, additional if isinstance(additional, dict) else {})
                check(val, child, label + '/' + key)
        elif isinstance(item, list):
            require(len(item) >= rule.get('minItems', 0) and len(item) <= rule.get('maxItems', len(item)), 'Invalid DI schema array size: ' + label)
            if rule.get('uniqueItems'):
                require(len({canonical(value) for value in item}) == len(item), 'Invalid DI schema duplicate items: ' + label)
            for index, val in enumerate(item):
                prefix = rule.get('prefixItems', [])
                check(val, prefix[index] if index < len(prefix) else rule.get('items', {}), label + '/' + str(index))
        elif isinstance(item, str):
            require(len(item) >= rule.get('minLength', 0), 'Invalid DI schema empty string: ' + label)
            if 'pattern' in rule:
                require(re.search(rule['pattern'], item) is not None, 'Invalid DI schema string pattern: ' + label)
        elif type(item) is int and 'minimum' in rule:
            require(item >= rule['minimum'], 'Invalid DI schema minimum: ' + label)
    check(value, schema, name)


def validate_audit(analysis):
    di = analysis['di']
    _schema(di, 'source-di.schema.json')
    require(di['files'] == {path: meta['sha256'] for path, meta in analysis['php_files'].items()}, 'DI exact PHP inventory differs')
    for name in ('members', 'registrations', 'attributes', 'guard_bridges'):
        for key, row in di[name].items():
            require(key == digest(canonical(row)), 'DI canonical ' + name + ' identity differs')
            if name != 'guard_bridges':
                require(di['files'].get(row['path']) == row['sha256'], 'DI site source hash differs')
            if name == 'members':
                require(all(site in analysis['sites'] and analysis['sites'][site]['path'] == row['path']
                            and row['call_span'][0] <= analysis['sites'][site]['byte_span'][0]
                            and row['call_span'][1] >= analysis['sites'][site]['byte_span'][1] for site in row['site_ids']),
                        'DI member site relation differs')
    return di


def validate_recipes(recipes, analysis=None):
    _schema(recipes, 'runtime-di-bindings.schema.json')
    ids = {}
    require({row['id'] for row in recipes['recipes']} == set(TECHNICAL_RECIPES), 'Exact finite technical recipe IDs required')
    for recipe in recipes['recipes']:
        require(recipe['id'] not in ids, 'Duplicate DI recipe ID')
        require({key: recipe[key] for key in TECHNICAL_RECIPES[recipe['id']]} == TECHNICAL_RECIPES[recipe['id']], 'Finite DI recipe semantic relation differs')
        ids[recipe['id']] = recipe
        require(recipe['lifetime'] == {'bind': 'transient', 'singleton': 'shared', 'scoped': 'scoped'}[recipe['api']], 'DI recipe lifetime differs')
        require((recipe['concrete_kind'] == 'class') == (recipe['concrete'] is not None and recipe['closure_witness'] is None), 'DI concrete/closure witness differs')
        require(recipe['concrete_kind'] != 'closure' or recipe['closure_witness'] is not None, 'DI closure witness required')
        if analysis is not None:
            matches = [row for row in analysis['di']['registrations'].values()
                       if row['path'] == recipe['source']['path'] and row['call_span'] == recipe['call_span']]
            require(len(matches) == 1, 'DI recipe exact AST registration required: ' + recipe['id'])
            row = matches[0]
            require(row['sha256'] == recipe['source']['sha256'], 'DI recipe actual source hash differs')
            for key in ('api', 'abstract', 'concrete_kind', 'concrete', 'enclosing_symbol', 'closure_witness', 'relay_sites'):
                require(row[key] == recipe[key], 'DI recipe AST ' + key + ' differs: ' + recipe['id'])
            require(row['receiver'] in {'$this', '$this->app'}, 'DI recipe receiver provenance unavailable')
            require(recipe['api'] == 'bind' and recipe['concrete_kind'] == 'closure' or recipe['relay_sites'], 'DI inherited relay/wrapper witness required')
    for recipe in ids.values():
        prior = recipe['replaces']
        if prior is not None:
            require(prior in ids and prior != recipe['id'], 'Unknown/self DI replacement')
            old = ids[prior]
            require(old['abstract'] == recipe['abstract'] and set(recipe['roles']) <= set(old['roles'])
                    and old['phase'] in {'base_bindings', 'provider_register'} and recipe['phase'] == 'runtime_init', 'DI replacement relation differs')
    return recipes


def derive_role_policy(analysis, selected, recipes):
    validate_audit(analysis)
    validate_recipes(recipes)
    exact(selected, {'runtime', 'role', 'process', 'records'}, 'selected structural projection')
    process, records = selected['process'], selected['records']
    require(set(process['records']) == set(records), 'DI exact selected record set differs')
    providers = sorted(key for key, row in records.items() if row['kind'] == 'provider'
                       and row['target'] in process['providers'] and row['disposition'] in {'active', 'pending_capability'})
    applicable = sorted(row['id'] for row in recipes['recipes'] if selected['role'] in row['roles']
                        and (row['provider'] in providers or row['provider'] in BASE_PROVIDERS))
    return {'schema_version': 1, 'runtime': selected['runtime'], 'process': selected['role'],
            'providers': providers, 'records': sorted(records), 'recipes': applicable}


def scan_inputs(root, paths):
    """Pure structural compiler AST input, never an accepted-bundle consumer."""
    request = {'root': str(root), 'paths': sorted(set(paths)), 'mode': 'analysis'}
    result = subprocess.run(['php', str(ROOT / 'scripts/hybrid/source-scan.php')], input=canonical(request), capture_output=True)
    require(result.returncode == 0, 'DI structural AST input failed: ' + result.stderr.decode(errors='replace'))
    value = json.loads(result.stdout)
    require(all(row['parse_status'] == 'parsed' for row in value['php_files'].values()), 'DI structural PHP parse uncertainty')
    validate_audit(value)
    return value


def _protected(di):
    return bool(any(row['identity'] not in INERT_BUILTINS for row in di['attributes'].values()) or di['registrations'] or di['guard_bridges']
                or any(row['dispatch'] in {'dynamic_static', 'static_callable'}
                       or row['static_class'] == 'Illuminate\\Container\\BoundMethod' and row['member'] == 'call'
                       or row['dispatch'] == 'instance_di' for row in di['members'].values()))


def verify_di_admission(root, analysis, selected, recipes, *, _context):
    di = validate_audit(analysis)
    require(di['files'] == {path: hash_value for path, hash_value in file_inventory(root).items() if path.endswith('.php')}, 'DI fresh complete source inventory differs')
    require(_context is not None and getattr(_context, '_key', None) is _CONTEXT_KEY and _context in _ISSUED_CONTEXTS, 'Private fresh DI source context required')
    require(_context.analysis is analysis and _context.root == str(root)
            and _context.analysis_sha256 == digest(canonical(analysis))
            and _context.selected_sha256 == digest(canonical(selected)), 'DI fresh source/role/context identity differs')
    if selected is None:
        require(not _protected(di), 'DI runtime/role/canonical structural inputs required')
        return {'status': 'di_source_verified', 'protected_sites': 0}
    policy = derive_role_policy(analysis, selected, recipes)
    require(_context.runtime == selected['runtime'] and _context.role == selected['role'], 'DI other role context unavailable')
    validate_recipes(recipes, analysis)
    admission = selected['process'].get('di_admission')
    exact(admission, {'schema_version', 'audit', 'policy_sha256', 'recipes_sha256'}, 'process admission')
    exact(admission['audit'], {'path', 'sha256'}, 'audit pointer')
    require(admission['schema_version'] == 1 and admission['audit'] == {'path': AUDIT_PATH, 'sha256': digest(audit_bytes(di))}, 'DI selected audit differs')
    require(admission['policy_sha256'] == digest(canonical(policy)), 'DI selected role policy differs')
    recipe_bytes = (root / RECIPE_PATH).read_bytes()
    require(json.loads(recipe_bytes) == recipes and admission['recipes_sha256'] == digest(recipe_bytes), 'DI selected recipe bytes differ')
    require((root / AUDIT_PATH).is_file(), 'Persisted staged DI audit required')
    require((root / AUDIT_PATH).read_bytes() == audit_bytes(di) and digest((root / AUDIT_PATH).read_bytes()) == admission['audit']['sha256'], 'Persisted DI audit bytes differ')
    # Check raw BoundMethod entrypoints first, before ordinary attribution can hide
    # their bypass of the runtime precheck. Reflector queries remain distinct.
    for row in di['members'].values():
        if row['static_class'] == 'Illuminate\\Container\\BoundMethod' and row['member'] == 'call':
            bridges = [bridge for bridge in di['guard_bridges'].values() if di['members'].get(bridge['static_site_id']) == row
                       and bridge['callee']['symbol'] == 'Illuminate\\Container\\Container::call']
            require(len(bridges) == 1 and row['enclosing_symbol'] == 'Illuminate\\Container\\Container::call', 'Raw BoundMethod::call unavailable')
            _verify_guards(root, di, bridges[0])
    for row in di['members'].values():
        require(row['dispatch'] != 'dynamic_static', 'Unresolved dynamic static DI dispatch unavailable')
        if row['dispatch'] == 'static_callable':
            require(row['static_class'] is not None and row['member'] is not None, 'Unresolved static callable unavailable')
            _verify_static_callable(root, analysis, row)
        if row['dispatch'] == 'instance_di' and row['member'] == 'extend':
            matches = [registration for registration in di['registrations'].values() if registration['path'] == row['path'] and registration['call_span'] == row['call_span']]
            require(len(matches) == 1 and matches[0]['abstract'] == 'url' and matches[0]['enclosing_symbol'] == 'Illuminate\\Routing\\RoutingServiceProvider::registerUrlGenerator' and matches[0]['receiver'] == '$this->app' and matches[0]['closure_witness'] is not None, 'Only exact existing URL extender is admitted')
            require('framework.provider.Routing.RoutingServiceProvider' in policy['providers'], 'Existing URL extender exact selected provider required')
        if row['dispatch'] == 'instance_di':
            require(row['member'] is not None, 'Unresolved dynamic member DI dispatch unavailable')
    for row in di['attributes'].values():
        _verify_attribute(root, analysis, row)
    for record in selected['records'].values():
        if record['kind'] == 'di_context':
            validate_context_record(root, record, selected, analysis)
    return {'status': 'di_source_verified', 'policy_sha256': digest(canonical(policy)),
            'members': len(di['members']), 'recipes': len(policy['recipes'])}


def _verify_guards(root, di, bridge):
    require(bool(_GUARD_SOURCE_HASHES), 'Implemented runtime guard source pins required')
    for path, expected in _GUARD_SOURCE_HASHES.items():
        require(di['files'].get(path) == expected and digest((root / path).read_bytes()) == expected, 'Runtime DI guard implementation/source differs')
    require(bridge['guard_descriptors'] and all(row['sha256'] == di['files'].get(row['path']) for row in bridge['guard_descriptors']), 'DI guard descriptors source differs')
    require(bridge['entry']['symbol'] == 'App\\Runtime\\RuntimeApplication::call', 'DI controlled Container call entry differs')


def _verify_attribute(root, analysis, row):
    identity = row['identity']
    if identity in INERT_BUILTINS:
        return
    path = FIELD_METADATA.get(identity)
    require(path is not None and row['scope'] == 'class' and path in analysis['di']['files'], 'Unknown/contextual DI attribute unavailable: ' + str(identity))
    require(analysis['di']['files'][path] == FIELD_METADATA_SOURCE_HASHES[identity] and digest((root / path).read_bytes()) == FIELD_METADATA_SOURCE_HASHES[identity], 'Field metadata exact source witness differs')
    from composition import ast_metadata
    classes = ast_metadata(root, path)['classes']
    require(identity in classes, 'Field metadata actual declaration required')
    declaration = classes[identity]
    flags = []
    for group in declaration['attributes']:
        for attribute in group['attrs']:
            if attribute['name'].get('resolved') == 'Attribute':
                args = attribute['args']
                require(len(args) == 1 and args[0]['value']['node'] == 'Expr_ClassConstFetch'
                        and args[0]['value']['class'].get('resolved') == 'Attribute', 'Field metadata actual Attribute target flags required')
                flags.append(args[0]['value']['name']['name'])
    require(flags == ['TARGET_CLASS'] and row['scope'] == 'class', 'Field metadata scope differs from actual declaration flags')
    require(declaration['parent'] is None and not declaration['traits'] and not declaration.get('interfaces')
            and set(declaration['methods']) <= {'__construct'}, 'Field metadata has unproven DI behavior')


def validate_context_record(root, record, selected=None, analysis=None):
    require(record['selector'] == 'parameter_name' and record['lifetime'] == 'invocation', 'Invalid di_context selector/lifetime')
    require(record['disposition'] in {'active', 'pending_capability'} and isinstance(record['capability'], str) and record['capability'], 'di_context operation capability required')
    require(isinstance(record['parameter'], str) and __import__('re').fullmatch(r'[A-Za-z_]\w*', record['parameter']), 'Invalid di_context parameter')
    exact(record['factory'], {'class', 'method', 'source'}, 'context factory')
    from composition import ast_metadata, source
    for key in ('target_source', 'registration_source'):
        exact(record[key], {'path', 'sha256', 'symbol', 'start_line', 'end_line'}, 'context ' + key)
    exact(record['factory']['source'], {'path', 'sha256', 'symbol', 'start_line', 'end_line'}, 'context factory source')
    require(record['source']['path'] == record['registration_source']['path'] and record['source']['sha256'] == record['registration_source']['sha256'], 'di_context registration/source differs')
    for descriptor in [record['target_source'], record['registration_source'], record['factory']['source']]:
        source(root, {'path': descriptor['path'], 'sha256': descriptor['sha256']}, record['id'])
        meta = ast_metadata(root, descriptor['path'])
        method = meta['di_methods'].get(descriptor['symbol'])
        require(method is not None and method['start_line'] == descriptor['start_line'] and method['end_line'] == descriptor['end_line'], 'di_context exact AST method/source range required')
    target = record['target_source']
    require(target['symbol'] == record['target'] + '::__construct', 'di_context target constructor differs')
    metadata = ast_metadata(root, target['path'])
    declaration = metadata['classes'].get(record['target'])
    require(declaration is not None, 'di_context unknown target unavailable')
    _reject_self_building_hierarchy(root, record['target'], metadata, analysis)
    parameters = metadata['di_methods'][target['symbol']]['parameters']
    matches = [p for p in parameters if p['name'] == record['parameter']]
    require(len(matches) == 1 and not matches[0]['variadic'] and not matches[0]['attributes'], 'di_context existing nonvariadic attribute-free parameter required')
    factory = record['factory']
    require(factory['source']['symbol'] == factory['class'] + '::' + factory['method'], 'di_context factory symbol differs')
    method = ast_metadata(root, factory['source']['path'])['di_methods'][factory['source']['symbol']]
    require(method['public'] and method['static'] and len(method['parameters']) == 1, 'di_context public static one-argument factory required')
    parameter = method['parameters'][0]
    require(not parameter['variadic'] and parameter['default'] is None and (parameter['type'] or {}).get('resolved') == 'App\\Runtime\\RuntimeApplication', 'di_context factory RuntimeApplication type required')
    if selected is not None:
        modules = next(profile['modules'] for profile in json.loads((ROOT / 'architecture/manifests/profiles.json').read_text())['profiles'] if profile['id'] == selected['runtime'])
        require(all(any(descriptor['path'].startswith('Modules/' + module + '/') for module in modules) for descriptor in [record['target_source'], record['factory']['source'], record['registration_source']]), 'di_context exact owning module source required')
        provider = selected['records'].get(record['provider'])
        require(provider is not None and provider['kind'] == 'provider' and provider['target'] in selected['process']['providers'], 'di_context exact selected enabled provider record required')
        require(record['registration_source']['path'] == provider['source']['path'] and record['registration_source']['symbol'] == provider['target'] + '::register', 'di_context literal provider register method required')
    if analysis is not None:
        matches = [row for row in analysis['di']['registrations'].values() if row['record_id'] == record['id']
                   and row['path'] == record['registration_source']['path'] and row['enclosing_symbol'] == record['registration_source']['symbol']]
        require(len(matches) == 1 and matches[0]['receiver'] in {'$app', '$this->app'}, 'di_context literal registration/source receiver required')


def _verify_static_callable(root, analysis, row):
    # Resolve from the independent source declarations, never a namespace allowlist.
    from composition import ast_metadata
    identity = row['static_class']
    matches = []
    for path in analysis['di']['files']:
        meta = ast_metadata(root, path)
        if identity in meta['classes']:
            matches.append((path, meta))
    require(len(matches) == 1, 'Static callable exact shipped class declaration required')
    method = matches[0][1]['di_methods'].get(identity + '::' + row['member'])
    require(method is not None and method['public'] and method['static'], 'Static callable exact public static declaration required')


def _reject_self_building_hierarchy(root, target, metadata, analysis):
    from composition import ast_metadata
    classes = dict(metadata['classes'])
    def inspect(name, seen):
        require(name != 'Illuminate\\Contracts\\Container\\SelfBuilding', 'di_context inherited SelfBuilding unavailable')
        require(name not in seen, 'di_context cyclic class/interface hierarchy')
        if name not in classes and analysis is not None:
            for path in analysis['di']['files']:
                classes.update(ast_metadata(root, path)['classes'])
                if name in classes:
                    break
        require(name in classes, 'di_context unproven class/interface hierarchy unavailable')
        declaration = classes[name]
        ancestors = declaration.get('interfaces', []) + declaration.get('traits', [])
        if declaration['parent'] is not None:
            ancestors.append(declaration['parent'])
        for ancestor in ancestors:
            inspect(ancestor, seen | {name})
    inspect(target, set())

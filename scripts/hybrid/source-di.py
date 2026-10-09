"""Closed DI source consumer. Authority is a fresh, private source-coverage context."""
import json
from pathlib import Path
from dataclasses import dataclass
import subprocess
import weakref

from artifacts import ROOT, canonical, digest, require, safe_relative, file_inventory

RECIPE_PATH = 'architecture/composition/runtime-di-bindings.json'
AUDIT_PATH = 'runtime/di-admission.json'
ESSENTIAL_SOURCE_PATHS = {
    'vendor/laravel/framework/src/Illuminate/Foundation/Application.php',
    'vendor/laravel/framework/src/Illuminate/Foundation/helpers.php',
    'vendor/laravel/framework/src/Illuminate/Foundation/EnvironmentDetector.php',
    'vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/LoadConfiguration.php',
    'app/Runtime/LoadRuntimeConfiguration.php', 'app/Runtime/CallbackAdmission.php',
    'app/Runtime/RecordBindingAdmission.php',
    'vendor/laravel/framework/src/Illuminate/Foundation/Configuration/ApplicationBuilder.php',
    'vendor/laravel/framework/src/Illuminate/Support/ServiceProvider.php',
    'vendor/laravel/framework/src/Illuminate/Events/Dispatcher.php',
    'vendor/composer/autoload_files.php', 'bootstrap/app.php',
}

BASE_PROVIDERS = {'Illuminate\\Foundation\\Application', 'App\\Runtime\\RuntimeApplication'}
INERT_BUILTINS = {'Attribute', 'SensitiveParameter', 'Deprecated', 'Override', 'ReturnTypeWillChange', 'AllowDynamicProperties'}
# Finite field metadata declarations, never namespace grants. Fresh declaration checks
# below prove no inheritance, interfaces, traits or executable methods beyond __construct.
FIELD_METADATA = {
    'Illuminate\\Database\\Eloquent\\Attributes\\Table': 'vendor/laravel/framework/src/Illuminate/Database/Eloquent/Attributes/Table.php',
    'Platform\\Contracts\\PersonalData': 'packages/kernel/src/Platform/Contracts/PersonalData.php',
}
FIELD_METADATA_SOURCE_HASHES = {'Illuminate\\Database\\Eloquent\\Attributes\\Table': '8c413956cc7d3affc6d131078fb186b9372fd6aaea75f9b848be41b395ac911d', 'Platform\\Contracts\\PersonalData': '51ad7c4201d7a543127d62877e0c5bc1802a695804199bea67344be9b44b045e'}
_GUARD_SOURCE_HASHES = {'app/Runtime/BindingAdmission.php': '3b894b5c723edb92db4d1bd2426f903a27d85f514e11c054fd353ec38242ead3', 'app/Runtime/CallbackAdmission.php': '2e7b75fbe07c64c1ab95e65904c191af3cb696a194b6e9da02c6fb42376200fd', 'app/Runtime/ContextualAdmission.php': 'aab8e6d65e3833606a53f8feeeb087f7bd09aed6d01fce26be5319139e9c3f6b', 'app/Runtime/LoadRuntimeConfiguration.php': 'fd9968357aa9a321bea0adeb5f17e7988f99f3b26f6230a1f69e16bf0667ae2b', 'app/Runtime/RecordBindingAdmission.php': '0ca7ee2f62defaf8abf91be445ed2b1a304132dd6290eda4564ed21265d45ed6', 'app/Runtime/RegistrationScope.php': 'fe7461fc83bb8d755fcdc4dff679a59edacfd84506d18fc1e222162d82357e3b', 'app/Runtime/RuntimeApplication.php': 'fb493fa3ea25fd8edbff04b798f263b19ce9b8437ca84cec5237f47c1812d8b0', 'app/Runtime/SourceDIAdmission.php': '9cb4239b25598cb0ba2f84a123f261fef88433fe0b07589ad6438100ccf490ab', 'vendor/laravel/framework/src/Illuminate/Container/Container.php': '8bbfbc5955205f817106077355a493952e685bc376653236a7188f20ff634ea8', 'vendor/laravel/framework/src/Illuminate/Foundation/Application.php': '842ce90400eeba748b1821b3e33b5a23322e2ad9cc9381e0a980052fa0e352ba', 'vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/LoadConfiguration.php': '83d3bafe062f219b207993da2425c94ff5d729b774b05c15904a62e706ba51a7', 'vendor/laravel/framework/src/Illuminate/Foundation/EnvironmentDetector.php': '9d32d84d3c2e488942aed295a69889a8826c80bb310ce40d60b90edddc8bc6cc', 'vendor/laravel/framework/src/Illuminate/Foundation/helpers.php': '84a94be4f68fd0f749a87f05a7cb1b78ddc07c7d2121b56c6f05ff6ef80d34c6'}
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
        if '$ref' in rule:
            require(rule['$ref'].startswith('#/'), 'Only local closed DI schema references')
            resolved = schema
            for part in rule['$ref'][2:].split('/'):
                resolved = resolved[part]
            check(item, resolved, label)
        if 'oneOf' in rule:
            successes = 0
            for alternative in rule['oneOf']:
                try:
                    check(item, alternative, label)
                    successes += 1
                except ValueError:
                    pass
            require(successes == 1, 'Invalid DI schema unique alternative: ' + label)
        for alternative in rule.get('allOf', []):
            check(item, alternative, label)
        if 'not' in rule:
            try:
                check(item, rule['not'], label)
            except ValueError:
                pass
            else:
                require(False, 'Invalid DI schema forbidden value: ' + label)
        if 'if' in rule:
            try:
                check(item, rule['if'], label)
            except ValueError:
                check(item, rule.get('else', {}), label)
            else:
                check(item, rule.get('then', {}), label)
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
                require((_php_identity(row[key]) == _php_identity(recipe[key]) if key in {'api', 'enclosing_symbol'} else row[key] == recipe[key]), 'DI recipe AST ' + key + ' differs: ' + recipe['id'])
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


def scan_inputs(root, paths, records=None):
    """Pure structural compiler AST input, never an accepted-bundle consumer."""
    request = {'root': str(root), 'paths': sorted(set(paths)), 'mode': 'analysis', 'records': records or {}}
    result = subprocess.run(['php', str(ROOT / 'scripts/hybrid/source-scan.php')], input=canonical(request), capture_output=True)
    require(result.returncode == 0, 'DI structural AST input failed: ' + result.stderr.decode(errors='replace'))
    value = json.loads(result.stdout)
    require(all(row['parse_status'] == 'parsed' for row in value['php_files'].values()), 'DI structural PHP parse uncertainty')
    validate_audit(value)
    return value


def _php_identity(value):
    """PHP class/method identity; descriptor bytes and source spelling stay literal."""
    return value.translate(str.maketrans('ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')) if isinstance(value, str) else value


def _identity_lookup(mapping, identity):
    matches = [value for key, value in mapping.items() if _php_identity(key) == _php_identity(identity)]
    require(len(matches) <= 1, 'Ambiguous PHP class/method identity')
    return matches[0] if matches else None


def _protected(di):
    return bool(any(_php_identity(row['identity']) not in {_php_identity(name) for name in INERT_BUILTINS} for row in di['attributes'].values()) or di['registrations'] or di['guard_bridges']
                or any(row['dispatch'] in {'dynamic_static', 'static_callable', 'static_value', 'reflection_execution'}
                       or _php_identity(row['static_class']) == 'illuminate\\container\\boundmethod' and _php_identity(row['member']) == 'call'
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
        if _php_identity(row['static_class']) == 'illuminate\\container\\boundmethod' and _php_identity(row['member']) == 'call':
            bridges = [bridge for bridge in di['guard_bridges'].values() if di['members'].get(bridge['static_site_id']) == row
                       and _php_identity(bridge['callee']['symbol']) == 'illuminate\\container\\container::call']
            require(len(bridges) == 1 and _php_identity(row['enclosing_symbol']) == 'illuminate\\container\\container::call', 'Raw BoundMethod::call unavailable')
            _verify_guards(root, di, bridges[0])
    relation_members = {}
    for relation in di['guard_bridges'].values():
        if relation.get('kind') != 'source_expression_relation':
            continue
        member_id = relation['member_id']
        require(member_id in di['members'] and member_id not in relation_members, 'Exact unique source-expression member required')
        row = di['members'][member_id]
        require(relation['operand'] == {'path': row['path'], 'sha256': row['sha256'], 'symbol': row['enclosing_symbol'], 'byte_span': row['call_span']}
                and relation['ordinary_site_ids'] == row['site_ids'], 'Source-expression operand/site join differs')
        parent = relation['parent']
        require(parent['path'] == row['path'] and parent['sha256'] == row['sha256']
                and parent['byte_span'][0] <= row['call_span'][0] < row['call_span'][1] <= parent['byte_span'][1], 'Source-expression parent containment differs')
        _verify_relation_sources(root, di, relation, policy)
        require(relation['mechanism'] != 'unavailable', 'Unavailable source-expression route: ' + member_id + ':' + relation['contract'].get('reason', 'unsupported'))
        relation_members[member_id] = relation
    for member_id, row in di['members'].items():
        require(row['dispatch'] != 'reflection_execution' or member_id in relation_members
                and relation_members[member_id]['mechanism'] == 'blocked_parent', 'Reflection executable bypass unavailable: ' + member_id)
        if row['dispatch'] == 'reflection_execution':
            continue
        if row['dispatch'] in {'dynamic_static', 'static_value'} or row['dispatch'] == 'static_callable' and row['static_class'] is None:
            if member_id not in relation_members:
                require(_context.classmap_sha256 == digest(canonical(_context.classmap)), 'Private language classmap identity differs')
                verify_language_static(root, analysis, row, _context.classmap)
            continue
        _reject_parent_bypass(row)
        require(row['dispatch'] != 'dynamic_static', 'Unresolved dynamic static DI dispatch unavailable')
        if row['dispatch'] == 'static_callable':
            require(row['static_class'] is not None and row['member'] is not None, 'Unresolved static callable unavailable')
            _verify_static_callable(root, analysis, row)
        if row['dispatch'] == 'instance_di' and row['member'] in {'setQueueResolver', 'setTransactionManagerResolver'}:
            origins = {canonical(origin): origin for relation in relation_members.values() for origin in relation['origins']
                       if origin['api'] == row['member'] and origin['registration'] == {
                           'path': row['path'], 'sha256': row['sha256'], 'symbol': row['enclosing_symbol'], 'byte_span': row['call_span']}}
            internal = row['path'] == 'app/Runtime/CallbackAdmission.php' and row['enclosing_symbol'] == 'App\\Runtime\\CallbackAdmission::sealDispatcher'
            require(len(origins) == 1 or internal, 'Dispatcher resolver setter needs exact sealed factory source origin')
        if row['dispatch'] == 'instance_di' and _php_identity(row['member']) == 'extend':
            matches = [registration for registration in di['registrations'].values() if registration['path'] == row['path'] and registration['call_span'] == row['call_span']]
            require(len(matches) == 1 and matches[0]['abstract'] == 'url' and _php_identity(matches[0]['enclosing_symbol']) == 'illuminate\\routing\\routingserviceprovider::registerurlgenerator' and matches[0]['receiver'] == '$this->app' and matches[0]['closure_witness'] is not None, 'Only exact existing URL extender is admitted')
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
    require(_php_identity(bridge['entry']['symbol']) == 'app\\runtime\\runtimeapplication::call', 'DI controlled Container call entry differs')


def _verify_attribute(root, analysis, row):
    identity = row['identity']
    if _php_identity(identity) in {_php_identity(name) for name in INERT_BUILTINS}:
        return
    declared_identity = next((name for name in FIELD_METADATA if _php_identity(name) == _php_identity(identity)), None)
    path = FIELD_METADATA.get(declared_identity)
    require(path is not None and row['scope'] == 'class' and path in analysis['di']['files'], 'Unknown/contextual DI attribute unavailable: ' + str(identity))
    require(analysis['di']['files'][path] == FIELD_METADATA_SOURCE_HASHES[declared_identity] and digest((root / path).read_bytes()) == FIELD_METADATA_SOURCE_HASHES[declared_identity], 'Field metadata exact source witness differs')
    from composition import ast_metadata
    classes = ast_metadata(root, path)['classes']
    declaration = _identity_lookup(classes, identity)
    require(declaration is not None, 'Field metadata actual declaration required')
    flags = []
    for group in declaration['attributes']:
        for attribute in group['attrs']:
            if _php_identity(attribute['name'].get('resolved')) == 'attribute':
                args = attribute['args']
                require(len(args) == 1 and args[0]['value']['node'] == 'Expr_ClassConstFetch'
                        and _php_identity(args[0]['value']['class'].get('resolved')) == 'attribute', 'Field metadata actual Attribute target flags required')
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
        method = _identity_lookup(meta['di_methods'], descriptor['symbol'])
        require(method is not None and method['start_line'] == descriptor['start_line'] and method['end_line'] == descriptor['end_line'], 'di_context exact AST method/source range required')
    target = record['target_source']
    require(_php_identity(target['symbol']) == _php_identity(record['target'] + '::__construct'), 'di_context target constructor differs')
    metadata = ast_metadata(root, target['path'])
    declaration = _identity_lookup(metadata['classes'], record['target'])
    require(declaration is not None, 'di_context unknown target unavailable')
    _reject_self_building_hierarchy(root, record['target'], metadata, analysis)
    parameters = _identity_lookup(metadata['di_methods'], target['symbol'])['parameters']
    matches = [p for p in parameters if p['name'] == record['parameter']]
    require(len(matches) == 1 and not matches[0]['variadic'] and not matches[0]['attributes'], 'di_context existing nonvariadic attribute-free parameter required')
    factory = record['factory']
    require(_php_identity(factory['source']['symbol']) == _php_identity(factory['class'] + '::' + factory['method']), 'di_context factory symbol differs')
    method = _identity_lookup(ast_metadata(root, factory['source']['path'])['di_methods'], factory['source']['symbol'])
    require(method['public'] and method['static'] and len(method['parameters']) == 1, 'di_context public static one-argument factory required')
    parameter = method['parameters'][0]
    require(not parameter['variadic'] and parameter['default'] is None and _php_identity((parameter['type'] or {}).get('resolved')) == 'app\\runtime\\runtimeapplication', 'di_context factory RuntimeApplication type required')
    if selected is not None:
        modules = next(profile['modules'] for profile in json.loads((ROOT / 'architecture/manifests/profiles.json').read_text())['profiles'] if profile['id'] == selected['runtime'])
        require(all(any(descriptor['path'].startswith('Modules/' + module + '/') for module in modules) for descriptor in [record['target_source'], record['factory']['source'], record['registration_source']]), 'di_context exact owning module source required')
        provider = selected['records'].get(record['provider'])
        require(provider is not None and provider['kind'] == 'provider' and provider['target'] in selected['process']['providers'], 'di_context exact selected enabled provider record required')
        require(record['registration_source']['path'] == provider['source']['path'] and _php_identity(record['registration_source']['symbol']) == _php_identity(provider['target'] + '::register'), 'di_context literal provider register method required')
    if analysis is not None:
        matches = [row for row in analysis['di']['registrations'].values() if row['record_id'] == record['id']
                   and row['path'] == record['registration_source']['path'] and _php_identity(row['enclosing_symbol']) == _php_identity(record['registration_source']['symbol'])]
        require(len(matches) == 1 and matches[0]['receiver'] in {'$app', '$this->app'}, 'di_context literal registration/source receiver required')


def _verify_static_callable(root, analysis, row):
    # Resolve from the independent source declarations, never a namespace allowlist.
    from composition import ast_metadata
    identity = row['static_class']
    matches = []
    for path in analysis['di']['files']:
        meta = ast_metadata(root, path)
        if _identity_lookup(meta['classes'], identity) is not None:
            matches.append((path, meta))
    require(len(matches) == 1, 'Static callable exact shipped class declaration required')
    method = _identity_lookup(matches[0][1]['di_methods'], identity + '::' + row['member'])
    require(method is not None and method['public'] and method['static'], 'Static callable exact public static declaration required')


def _reject_self_building_hierarchy(root, target, metadata, analysis):
    from composition import ast_metadata
    classes = dict(metadata['classes'])
    def inspect(name, seen):
        require(_php_identity(name) != 'illuminate\\contracts\\container\\selfbuilding', 'di_context inherited SelfBuilding unavailable')
        require(_php_identity(name) not in seen, 'di_context cyclic class/interface hierarchy')
        if _identity_lookup(classes, name) is None and analysis is not None:
            for path in analysis['di']['files']:
                classes.update(ast_metadata(root, path)['classes'])
                if _identity_lookup(classes, name) is not None:
                    break
        declaration = _identity_lookup(classes, name)
        require(declaration is not None, 'di_context unproven class/interface hierarchy unavailable')
        ancestors = declaration.get('interfaces', []) + declaration.get('traits', [])
        if declaration['parent'] is not None:
            ancestors.append(declaration['parent'])
        for ancestor in ancestors:
            inspect(ancestor, seen | {_php_identity(name)})
    inspect(target, set())


_LANGUAGE_FAMILY_CACHE = {}


def _language_operand(root, row):
    from composition import ast_metadata
    facts = ast_metadata(root, row['path'])['di_operands'].get(row['path'] + ':' + ':'.join(map(str, row['call_span'])))
    require(facts is not None and facts['language_class'] in {'self', 'parent', 'static'}
            and row['dispatch'] in {'dynamic_static', 'static_call'} and row['member'] is not None,
            'Only lexical literal language-static methods have a finite family')
    lexical = _php_identity(facts['lexical'])
    require(not lexical.startswith(('app\\runtime\\', 'illuminate\\container\\',
        'illuminate\\foundation\\application::', 'illuminate\\foundation\\bootstrap\\loadconfiguration::')),
        'Sensitive runtime methods require their actual private guard relation')
    return facts


def verify_language_static(root, analysis, row, classmap):
    """Literal PHP language dispatch only; values/callbacks never enter this route."""
    facts = _language_operand(root, row)
    require(isinstance(classmap, dict) and classmap, 'Language-static selected classmap required')
    files = analysis['di']['files']
    key = (str(root), digest(canonical(files)), digest((ROOT / 'scripts/hybrid/source-scan.php').read_bytes()),
           digest((ROOT / 'scripts/hybrid/source-di.php').read_bytes()))
    if key not in _LANGUAGE_FAMILY_CACHE:
        request = {'root': str(root), 'paths': sorted(files), 'mode': 'declarations', 'class_families_only': True}
        result = subprocess.run(['php', str(ROOT / 'scripts/hybrid/source-scan.php')], input=canonical(request), capture_output=True)
        require(result.returncode == 0, 'Fresh language family metadata failed: ' + result.stderr[-2000:].decode(errors='replace'))
        value = json.loads(result.stdout)
        exact(value, {'classes', 'di_methods'}, 'language family metadata')
        _LANGUAGE_FAMILY_CACHE.clear()
        _LANGUAGE_FAMILY_CACHE[key] = value
    metadata = _LANGUAGE_FAMILY_CACHE[key]
    classes = metadata['classes']
    selected = {_php_identity(name): path for name, path in classmap.items()}
    def declaration(name):
        value = _identity_lookup(classes, name)
        require(value is not None and selected.get(_php_identity(name)) == value['path']
                and value['path'] in files and digest((root / value['path']).read_bytes()) == files[value['path']],
                'Language-static unknown/unselected class: ' + name)
        return value
    def method(name, wanted, seen=frozenset()):
        identity = _php_identity(name)
        require(identity not in seen, 'Cyclic language-static inheritance/traits')
        current = declaration(name)
        descriptor = _identity_lookup(metadata['di_methods'], name + '::' + wanted)
        if wanted.lower() in current['methods']:
            require(descriptor is not None and not descriptor['abstract'], 'Language-static abstract/missing actual method')
            return descriptor
        seen = seen | {identity}
        for alias in current['aliases']:
            if (alias['name'] or alias['method']) == wanted.lower():
                traits = [alias['trait']] if alias['trait'] else current['traits']
                matches = [value for trait in traits if (value := method(trait, alias['method'], seen)) is not None]
                require(len(matches) == 1, 'Ambiguous language-static trait alias')
                return matches[0]
        traits = list(current['traits'])
        for precedence in current['precedence']:
            if precedence['method'] == wanted.lower():
                require(precedence['trait'] in traits, 'Unknown language-static trait precedence')
                traits = [trait for trait in traits if trait not in precedence['instead_of']]
        matches = [value for trait in traits if (value := method(trait, wanted, seen)) is not None]
        require(len(matches) <= 1, 'Ambiguous language-static trait method')
        return matches[0] if matches else method(current['parent'], wanted, seen) if current['parent'] else None
    def directly_uses(name, trait, seen=frozenset()):
        identity = _php_identity(name)
        require(identity not in seen, 'Cyclic language-static trait use')
        current = _identity_lookup(classes, name)
        require(current is not None, 'Unknown language-static trait declaration')
        return any(_php_identity(item) == _php_identity(trait) or directly_uses(item, trait, seen | {identity})
                   for item in current['traits'])
    require('::' in facts['lexical'], 'Language-static lexical class method required')
    caller, caller_method = facts['lexical'].rsplit('::', 1)
    lexical = declaration(caller)
    if lexical['kind'] == 'trait':
        targets = sorted(name for name, info in classes.items() if info['kind'] == 'class' and directly_uses(name, caller))
        require(targets, 'Language-static trait has no actual selected consumer')
        for name in targets:
            declaration(name)
    else:
        require(lexical['kind'] == 'class', 'Language-static interface dispatch is unproven')
        targets = [caller]
    keyword = facts['language_class']
    joins = []
    caller_descriptor = _identity_lookup(metadata['di_methods'], facts['lexical'])
    require(caller_descriptor is not None and caller_descriptor['descriptor']['path'] == row['path'],
            'Language-static actual lexical method/source required')
    for target in targets:
        target_declaration = declaration(target)
        if keyword == 'static':
            require(target_declaration['final'] and not target_declaration['abstract'],
                    'Language-static extensible/unknown late-static family unavailable')
        if keyword == 'parent':
            require(target_declaration['parent'] is not None, 'Language-static parent declaration missing')
            target = target_declaration['parent']
        callee = method(target, row['member'])
        require(callee is not None, 'Language-static unknown actual method: ' + target + '::' + row['member'])
        require(not _php_identity(callee['descriptor']['symbol']).startswith(('app\\runtime\\', 'illuminate\\container\\', 'illuminate\\foundation\\application::', 'illuminate\\foundation\\bootstrap\\loadconfiguration::')),
                'Sensitive runtime callee requires its actual private guard relation')
        if callee['private']:
            owner = callee['descriptor']['symbol'].rsplit('::', 1)[0]
            require(keyword != 'parent' and (_php_identity(owner) == _php_identity(target)
                    or _identity_lookup(classes, owner)['kind'] == 'trait' and directly_uses(target, owner)),
                    'Language-static private method outside actual declaring scope')
        require(callee['static'] or facts['instance_scope'], 'Language-static nonstatic method needs actual instance scope')
        joins.append({'target': target, 'callee': callee['descriptor']})
    return {'keyword': keyword, 'member': row['member'], 'caller': caller_descriptor['descriptor'], 'targets': joins,
            'classmap_sha256': digest(canonical(classmap)), 'source_files_sha256': digest(canonical(files))}


def _reject_parent_bypass(row):
    protected = {'configure', 'setinstance', 'getinstance', 'bindmethod', 'callmethodbinding', 'alwaysuse'}
    parent = _php_identity(row['static_class'])
    if row['dispatch'] not in {'static_call', 'static_callable'} or _php_identity(row['member']) not in protected:
        return
    safe = {
        ('app\\runtime\\runtimeapplication::setinstance', 'illuminate\\foundation\\application', 'setinstance'),
        ('app\\runtime\\runtimeapplication::setinstance', 'illuminate\\container\\container', 'setinstance'),
        ('app', 'illuminate\\container\\container', 'getinstance'),
    }
    if parent in {'illuminate\\foundation\\application', 'illuminate\\container\\container', 'illuminate\\foundation\\bootstrap\\loadconfiguration'}:
        require(row['dispatch'] == 'static_call' and
                (_php_identity(row['enclosing_symbol']), parent, _php_identity(row['member'])) in safe,
                'Direct parent DI bypass unavailable')


def _verify_relation_sources(root, di, relation, policy):
    _verify_relation_ast(root, di, relation)
    def descriptors(value):
        if isinstance(value, dict):
            if set(value) == {'path', 'sha256', 'symbol', 'byte_span'}:
                path = safe_relative(value['path'])
                require(di['files'].get(path) == value['sha256'] and digest((root / path).read_bytes()) == value['sha256'],
                        'Source-expression descriptor bytes differ')
                require(0 <= value['byte_span'][0] < value['byte_span'][1] <= (root / path).stat().st_size,
                        'Source-expression descriptor span differs')
            else:
                for child in value.values(): descriptors(child)
        elif isinstance(value, list):
            for child in value: descriptors(child)
    descriptors(relation)
    for origin in relation['origins']:
        require(origin['recipe_id'] is None or origin['recipe_id'] in policy['recipes'], 'Source origin recipe not selected')
        require(origin['provider_record'] is None or origin['provider_record'] in policy['providers'], 'Source origin provider not selected')
        require(origin['record_id'] is None or origin['record_id'] in policy['records'], 'Source origin record not selected')
    if relation['mechanism'] == 'binding_factory':
        require(set(relation['contract']['source_record_ids']) <= set(policy['records']), 'Source-record factory needs exact selected records')
    require(relation['guard_descriptors'], 'Source-expression runtime guards required')
    for path, expected in _GUARD_SOURCE_HASHES.items():
        require(di['files'].get(path) == expected and digest((root / path).read_bytes()) == expected,
                'Runtime DI source-expression implementation/source differs')


def refresh_recipe_witnesses(root, recipes, analysis):
    """Return candidate witness refresh; only root writes generated recipe authority."""
    import copy
    result = copy.deepcopy(recipes)
    for recipe in result['recipes']:
        semantic = TECHNICAL_RECIPES[recipe['id']]
        matches = [row for row in analysis['di']['registrations'].values()
                   if row['api'] == semantic['api'] and row['abstract'] == semantic['abstract']
                   and _php_identity(row['enclosing_symbol']) == _php_identity(semantic['enclosing_symbol'])
                   and row['concrete_kind'] == semantic['concrete_kind'] and row['concrete'] == semantic['concrete']]
        require(len(matches) == 1, 'Recipe refresh needs exact original AST semantic registration: ' + recipe['id'])
        row = matches[0]
        recipe.update(source={'path': row['path'], 'sha256': row['sha256']},
                      call_span=row['call_span'], closure_witness=row['closure_witness'], relay_sites=row['relay_sites'])
    validate_recipes(result, analysis)
    return result


def _verify_relation_ast(root, di, relation):
    from composition import ast_metadata
    def method(descriptor):
        metadata = ast_metadata(root, descriptor['path'])
        row = _identity_lookup(metadata['di_methods'], descriptor['symbol'])
        require(row is not None and row['descriptor'] == descriptor, 'Source-expression actual method descriptor differs')
        return row
    method(relation['entry'])
    for descriptor in relation['guard_descriptors']:
        method(descriptor)
    row = di['members'][relation['member_id']]
    metadata = ast_metadata(root, row['path'])
    facts = metadata['di_operands'].get(row['path'] + ':' + ':'.join(map(str, row['call_span'])))
    require(facts is not None and facts['parent'] == relation['parent'], 'Source-expression actual AST parent differs')
    mechanism = relation['mechanism']
    contract = relation['contract']
    if mechanism == 'source_value_binding':
        branches = [branch for branch in metadata['di_branches'] if branch['registration'] == contract['offset_registration']]
        require(len(branches) == 1 and branches[0]['scalar_witness'] == contract['closure_witness'], 'Exact parent scalar branch witness differs')
        branch = branches[0]
        require(branch['condition_ast']['node'] == 'Expr_Instanceof'
                and _php_identity(branch['condition_ast']['class'].get('resolved')) == 'closure'
                and branch['yes_ast'] == {'node': 'Expr_Variable', 'name': 'value'}
                and branch['no_ast']['node'] == 'Expr_ArrowFunction'
                and branch['no_ast']['expr'] == {'node': 'Expr_Variable', 'name': 'value'}
                and contract['closure_witness']['captures'] == [{'name': 'value', 'by_reference': False}]
                and contract['closure_witness']['parameters'] == [], 'Only actual scalar offsetSet arrow branch is admitted')
    elif mechanism == 'environment_setup_invocation':
        declared = method(contract['method'])
        require(declared['public'] and not declared['static'] and len(declared['parameters']) == 1
                and declared['parameters'][0]['variadic'], 'Actual bound environment method declaration differs')
        method(contract['setup']); method(contract['detector'])
    elif mechanism == 'blocked_parent':
        method(contract['override'])
    elif mechanism == 'global_warm_helper':
        require(metadata['di_functions'].get('app') == contract['helper'], 'Actual app helper declaration differs')
        method(contract['getter'])
    for origin in relation['origins']:
        source = origin['registration']
        actual = ast_metadata(root, source['path'])
        if origin['value_kind'] == 'source_value_closure':
            matches = [branch for branch in actual['di_branches'] if branch['registration'] == source
                       and branch['scalar_witness'] == origin['witness']]
        else:
            matches = [candidate for candidate in actual['di_origins']
                       if candidate['registration'] == source and candidate['api'] == origin['api']
                       and candidate['callback'] == origin['callback'] and candidate['witness'] == origin['witness']
                       and (candidate['selector'] == origin['selector'] or candidate['selector'] is None
                            and source['symbol'] == 'App\\Runtime\\RuntimeApplication::__construct'
                            and origin['api'] == 'beforeResolving')]
        require(len(matches) == 1, 'Source origin actual AST registration/callback differs')


def verify_guarded_app_lookup(root, analysis, symbols, site_id):
    """App helper identity and a guarded real caller close this one v1 pending lookup."""
    site = analysis['sites'][site_id]
    require(site['resolved_target'] in {None, 'app'} and site['token_kind'] == 'function_call', 'Only actual app helper calls use guarded lookup')
    lookup = symbols['lookups'].get(site_id, {})
    require(lookup.get('status') == 'exact_name_availability_pending' and bool(lookup.get('candidates')) and lookup['candidates'][-1] == 'app',
            'App helper exact pending v1 lookup required')
    require(not any(candidate.lower() in symbols['functions'] for candidate in lookup['candidates'][:-1]),
            'Namespace app shadow remains unavailable')
    declarations = symbols['functions'].get('app', [])
    helpers = [relation for relation in analysis['di']['guard_bridges'].values()
               if relation.get('mechanism') == 'global_warm_helper']
    require(len(declarations) == 1 and helpers, 'Unique actual app helper producer required')
    declaration = declarations[0]
    require(declaration['availability'] == 'runtime_function' and declaration['path'] == 'vendor/laravel/framework/src/Illuminate/Foundation/helpers.php',
            'Actual conditional framework app function required')
    matched = False
    for relation in helpers:
        helper = relation['contract']['helper']
        require(all(declaration[key] == helper[key] for key in ('path', 'sha256', 'byte_span')), 'App helper producer/source declaration differs')
        for caller in relation['contract']['guarded_callers']:
            if (caller['path'] == site['path'] and caller['sha256'] == analysis['php_files'][site['path']]['sha256']
                    and caller['byte_span'][0] <= site['byte_span'][0] < site['byte_span'][1] <= caller['byte_span'][1]):
                from composition import ast_metadata
                nested = [closure for closure in ast_metadata(root, site['path'])['di_closures']
                          if closure['byte_span'][0] <= site['byte_span'][0] < site['byte_span'][1] <= closure['byte_span'][1]]
                if nested and min(nested, key=lambda value: value['byte_span'][1] - value['byte_span'][0])['byte_span'] == caller['byte_span']:
                    matched = True
    require(matched, 'App helper needs an actual guarded recipe/callback caller')
    composer = 'vendor/composer/autoload_files.php'
    require(analysis['di']['files'].get(composer) == digest((root / composer).read_bytes()), 'Actual Composer helper load identity differs')
    from composition import ast_metadata
    tree = ast_metadata(root, composer)['file_ast'][composer]
    returns = [node for node in tree if node.get('node') == 'Stmt_Return']
    require(len(returns) == 1 and returns[0]['expr']['node'] == 'Expr_Array', 'Actual generated Composer files array required')
    assignments = [node['expr'] for node in tree if node.get('node') == 'Stmt_Expression']
    vendor = [assignment for assignment in assignments if assignment.get('node') == 'Expr_Assign'
              and assignment.get('var') == {'node': 'Expr_Variable', 'name': 'vendorDir'}]
    require(len(vendor) == 1 and vendor[0]['expr']['node'] == 'Expr_FuncCall'
            and vendor[0]['expr']['name'].get('resolved') == 'dirname'
            and len(vendor[0]['expr']['args']) == 1
            and vendor[0]['expr']['args'][0]['value'] == {'node': 'Scalar_MagicConst_Dir'},
            'Actual Composer vendor directory derivation required')
    helper_values = [item['value'] for item in returns[0]['expr']['items'] if item is not None]
    expected = {'node': 'Expr_BinaryOp_Concat', 'left': {'node': 'Expr_Variable', 'name': 'vendorDir'},
                'right': {'node': 'Scalar_String', 'value': '/laravel/framework/src/Illuminate/Foundation/helpers.php'}}
    require(helper_values.count(expected) == 1, 'Actual Composer array must load exact framework helper once')
    return 'app'

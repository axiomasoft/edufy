#!/usr/bin/env python3
"""Offline, deterministic code/registration discovery. No Laravel boot, SQL or eval.

The token scanner finds lexical references, not a complete runtime call graph.
Dynamic registration witnesses and still-unresolved candidates are separate evidence.
"""
from __future__ import annotations
import argparse
import collections
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
PLAN = 'plans/2026.10.08-№2-EDUFY-HYBRID'
ART = PLAN + '/artifacts/A1/links'
BUILTINS = {'array', 'bool', 'callable', 'float', 'int', 'iterable', 'mixed', 'never', 'null', 'object', 'self', 'static', 'string', 'void', 'parent'}
KERNEL = {
    'Contracts/AuditKey': 'Value identifying an owner-local audit record; no query or business policy.',
    'Contracts/AuditRecord': 'Technical audit envelope; no owner policy or database access.',
    'Contracts/EventEnvelopeData': 'Serializable event envelope without executable domain references.',
    'Contracts/TenantContext': 'Local scope context port; implementation must be profile-local.',
    'Contracts/NamedTransition': 'Local FSM transition descriptor; closures are local-only, never wire data.',
    'Contracts/NamedCreationTransition': 'Local FSM creation descriptor; closures stay in owner runtime.',
    'Contracts/NamedStateCarrier': 'Snapshot-based local FSM carrier; no global model catalog.',
    'Contracts/PersonalData': 'Technical attribute marking owner-local subject metadata.',
    'Domain/Models/ModelSnapshot': 'Generic local Eloquent snapshot/scalar codec; never exports an ORM instance.',
    'Infrastructure/StateMachine/StateMachinePolicyDenied': 'Technical local FSM exception marker.',
}

def read(path):
    return json.loads((ROOT / path).read_text())

def digest(path):
    return hashlib.sha256((ROOT / path).read_bytes()).hexdigest()

def source(path, line=1):
    return {'path': path, 'line': line, 'sha256': digest(path)}

def identity(prefix, *parts):
    return prefix + '-' + hashlib.sha256(json.dumps(parts, ensure_ascii=False).encode()).hexdigest()[:20]

def safe_files(directory, suffix='.php'):
    base = ROOT / directory
    if not base.exists() or base.is_symlink():
        return []
    return sorted(str(p.relative_to(ROOT)) for p in base.rglob('*' + suffix)
                  if not any(x.lower() == 'insiders' for x in p.parts)
                  and not any(q.is_symlink() for q in [p, *p.parents] if q != ROOT.parent)
                  and p.is_file())

def attribute_dynamic(candidate, witnesses):
    evidence = candidate['source']
    witness = witnesses.get((evidence['path'], evidence['line'], candidate['category']))
    candidate['witness'] = witness['id'] if witness else None
    candidate['status'] = 'witnessed_dynamic_path_actual_trace_pending' if witness else 'open_manual_attribution'
    candidate['target'] = {'kind': 'local', 'contract': 'R1', 'version': 'planned-v1', 'implementation_state': 'A2_closed_inputs_pending'}
    candidate['verification'] = {'source_hash': 'verified', 'manual': 'attributed_input_origin' if witness else 'pending', 'runtime': 'not_run'}
    if witness:
        candidate['attribution'] = {'input_origin': witness['current_mechanism'], 'target_rule': witness['target'], 'owning_slices': witness['owning_slices'], 'runtime_limit': witness.get('runtime_limit', 'No runtime execution claimed.')}

def strict_attribution_errors(links, dynamic):
    return [x['source'] for x in dynamic if x['status'] == 'open_manual_attribution'] + [x['source'] for x in links if x['verification'].get('undeclared_symbol_attribution') == 'open_manual_attribution']

def run(args):
    modules_doc = read('architecture/manifests/modules.json')
    profiles_doc = read('architecture/manifests/profiles.json')
    packages_doc = read('architecture/manifests/packages.json')
    modules = {m['name']: m for m in modules_doc['modules']}
    profiles = {p['id']: p for p in profiles_doc['profiles']}
    plan = read(PLAN + '/service-catalog.json')
    slices = {p['id']: p['behavior_slice'] for p in plan['profiles']}
    services = {m: p['id'] for p in profiles.values() for m in p['modules']}
    declared = {(e['consumer_module'], e['provider_module']) for e in plan['declared_module_edges']}
    package_paths = {}
    paths = set()
    for directory in ['Modules', 'app', 'bootstrap', 'config', 'routes', 'database']:
        paths.update(p for p in safe_files(directory) if '/tests/' not in p and not p.startswith('bootstrap/cache/'))
    for package in packages_doc['packages']:
        installed = package.get('provenance', {}).get('installed_path')
        if installed and (ROOT / installed).is_dir():
            # Scan all private package registrations and provider entrypoints of other packages.
            candidates = [p for p in safe_files(installed) if not any(segment in p.split('/') for segment in ['tests', 'examples', 'docs', 'stubs'])] if package['id'].startswith('axioma-studio/') else [x['path'] for x in package.get('provider_files', [])]
            for path in candidates:
                if (ROOT / path).is_file():
                    paths.add(path)
                    package_paths[path] = package['id']
    scan = json.loads(subprocess.run([args.php, str(ROOT / 'scripts/hybrid/token-scan.php'), '--stdin-paths'], input='\n'.join(sorted(paths)), text=True, check=True, capture_output=True, cwd=ROOT).stdout)
    scanned = {f['path']: f for f in scan['files']}
    declarations = {d['name']: {'path': f['path'], 'line': d['line'], 'kind': d['kind']} for f in scan['files'] for d in f['declarations']}
    queue_classes = {d['name'] for f in scan['files'] for d in f['declarations'] if any(r['name'] == 'Illuminate\\Contracts\\Queue\\ShouldQueue' for r in f['references'])}
    kernel_classes = {'Platform\\' + p.replace('/', '\\') for p in KERNEL}
    package_by_id = {p['id']: p for p in packages_doc['packages']}

    def owner_path(path):
        if path.startswith('Modules/'):
            return path.split('/')[1]
        if path in package_paths:
            return 'package:' + package_paths[path]
        return 'Composition'

    def owner_class(name):
        first = name.split('\\')[0]
        if first in modules:
            return first
        declaration = declarations.get(name)
        if declaration:
            return owner_path(declaration['path'])
        if first == 'App':
            return 'Composition'
        return None

    def service(module):
        if module in services:
            return services[module]
        if module.startswith('package:'):
            package = package_by_id[module.removeprefix('package:')]
            owners = package.get('consumer_profiles', [])
            return owners[0] if len(owners) == 1 else 'package-per-profile'
        return 'composition'

    def target(consumer, owner, name, kind, member=None):
        if name in kernel_classes:
            return {'kind': 'kernel', 'contract': 'R1', 'version': 1, 'implementation_state': 'explicit_source_candidate_A2_extraction_pending'}
        if owner.startswith('package:') and consumer != owner:
            package = package_by_id[owner.removeprefix('package:')]
            allowed_profiles = package.get('consumer_profiles', [])
            consumer_profiles = package_by_id[consumer.removeprefix('package:')].get('consumer_profiles', []) if consumer.startswith('package:') else [service(consumer)] if consumer in services else []
            permitted = bool(consumer_profiles) and set(consumer_profiles).issubset(allowed_profiles)
            return {
                'kind': 'local' if permitted else 'API', 'contract': 'R1/package-composition', 'version': 'planned-v1',
                'implementation_state': 'A2_explicit_profile_registration_required' if permitted else 'A2_owner_adapter_transition_required',
                'package': package['id'], 'package_consumer_profiles': allowed_profiles,
                'requesting_profiles': consumer_profiles, 'local_import_permitted': permitted,
                'transition': 'Closed package registration within listed consumer profiles.' if permitted else 'Remove the out-of-profile PHP coupling; use the product owner API and a Principal adapter in the package-owning profile. An empty profile list gives no runtime activation permission.',
                'checks_pending': ['A2_closed_artifact_and_package_matrix'] if permitted else ['A2_foreign_package_import_denial', 'B2_Principal_adapter', 'A5_owner_contract'],
            }
        if consumer == owner or service(consumer) == service(owner):
            return {'kind': 'local', 'contract': 'R1', 'version': 1, 'implementation_state': 'local_owner_port_review_pending'}
        if name == 'Identity\\Contracts\\CanonicalAccountResolver':
            guard = member == 'assertWritable' and kind in ['typed_receiver_call', 'container_receiver_call', 'static_access']
            return {'kind': 'K1' if guard else 'API', 'contract': 'K1' if guard else 'Identity/canonical-account', 'version': 'planned-v1', 'implementation_state': 'B2_reference_guard_required' if guard else 'B2_owner_lookup_adapter_required', 'scope': 'assertWritable new-reference guard only; effectiveId/historyIds are owner API reads. Importing/resolving the mixed interface grants no SQL capability.', 'method_targets': {'assertWritable': 'K1', 'effectiveId': 'API', 'historyIds': 'API'}}
        if name in {'Files\\Contracts\\AttachFile', 'Files\\Contracts\\PublishFile', 'Files\\Contracts\\ReplaceAttachments'}:
            return {'kind': 'K2', 'contract': 'K2', 'version': 1, 'implementation_state': 'B3_prepare_commit_split_required', 'scope': 'Only strict binding commit; uploads/downloads remain API.'}
        if kind == 'event_subscription':
            return {'kind': 'event', 'contract': 'E1', 'version': 1, 'implementation_state': 'B1_and_owner_adapter_required'}
        if consumer == 'Composition':
            return {'kind': 'local', 'contract': 'R1', 'version': 1, 'implementation_state': 'A2_explicit_profile_registration_required'}
        return {'kind': 'API', 'contract': 'W1' if owner != 'Platform' else 'R1/Platform', 'version': None, 'implementation_state': 'A5_wire_contract_and_owner_adapter_required'}

    links = []
    registrations = []
    dynamic = []
    witnesses = read(ART + '/manual-witnesses.json')['witnesses']
    for witness in witnesses:
        for evidence in witness['sources']:
            if digest(evidence['path']) != evidence['sha256']:
                raise ValueError('Stale manual witness ' + witness['id'] + ': ' + evidence['path'])
    witness_paths = {s['path']: w['id'] for w in witnesses for s in w['sources']}
    dynamic_witnesses = {(s['path'], s['line'], s['category']): w for w in witnesses for s in w.get('covered_dynamic_sites', [])}

    def make_link(path, line, consumer, owner, name, kind, member=None, details=None):
        f = scanned.get(path)
        transaction_lines = [] if f is None else [c['line'] for c in f['calls'] if c['name'] in ['transaction', 'beginTransaction', 'commit', 'rollBack']]
        atomicity = {'state': 'lexical_reference_no_effect_proven' if kind in ['import', 'type_or_name', 'attribute', 'inheritance', 'trait_use'] else 'in_process_call_or_registration_candidate', 'transaction_scope': 'not_inferred', 'transaction_markers_in_file': transaction_lines, 'shared_connection': 'not_proven_by_lexical_scan'}
        atomicity['enclosing_transaction_calls'] = [] if f is None else [{'line': c['line'], 'end_line': c['end_line'], 'receiver': c['receiver']} for c in f['calls'] if c['name'] == 'transaction' and c['line'] <= line <= c['end_line']]
        t = target(consumer, owner, name, kind, member)
        t['port_candidate'] = {'id': identity('port', owner, name, member), 'owner': owner, 'current_symbol': name, 'current_member': member, 'meaning': 'Observed PHP surface to migrate; target wire signature is not invented.'}
        if t['version'] is None:
            t['version'] = 'planned-v1'
        context = 'test_fixture' if any(s in path.split('/') for s in ['factories', 'seeders', 'Testing', 'tests']) else 'migration' if '/migrations/' in path else 'composition' if consumer == 'Composition' or 'ServiceProvider' in path or '/config/' in path else 'runtime_source'
        item = {'id': identity('code', path, line, consumer, owner, name, kind, member), 'source': source(path, line), 'consumer_module': consumer, 'owner_module': owner, 'consumer_service': service(consumer), 'owner_service': service(owner), 'symbol': name, 'member': member, 'current_mechanism': kind, 'current_atomicity': atomicity, 'target': t, 'owning_slice': {'consumer': slices.get(service(consumer), 'A2'), 'owner': slices.get(service(owner), 'A2'), 'composition': 'A2', 'contract': 'A5'}, 'verification': {'static': 'token_resolved' if f else 'metadata_resolved', 'symbol_declared': name in declarations, 'runtime': 'not_run', 'contract_check': 'pending_A5', 'witness': witness_paths.get(path)}, 'status': 'attributed_static_pending_runtime', 'confidence': 'lexical_exact_not_runtime', 'declared_module_edge': consumer == owner or (consumer, owner) in declared}
        if details:
            item['details'] = details
        item['execution_context'] = context
        item['effect_evidence'] = 'static_callsite' if kind in ['typed_receiver_call', 'container_receiver_call', 'static_access', 'new', 'event_subscription', 'container_resolution_call', 'container_binding_call', 'model_relation_call'] else 'lexical_dependency_only'
        if path in witness_paths:
            atomicity['manual_witness'] = witness_paths[path]
        if name not in declarations:
            known_nonclasses = {
                ('vendor/axioma-studio/azguard-core/src/Commands/Concerns/ResolvesUserModel.php', 'App\\Models\\User'): 'package fallback; actual default Identity User, but CLI --model/AUTH_MODEL overrides require A2 denial',
                ('vendor/axioma-studio/chatom/src/Console/Commands/MakePanelCommand.php', 'App\\Chatom\\Models'): 'scaffold output namespace, not an executable class',
                ('vendor/axioma-studio/chatom/src/Console/Commands/MakePanelCommand.php', 'App\\Chatom\\Panels'): 'scaffold output namespace, not an executable class',
            }
            item['verification']['undeclared_symbol_attribution'] = known_nonclasses.get((path, name), 'open_manual_attribution')
        links.append(item)
        return item

    def registration(path, line, category, expression, refs=None, extra=None):
        owner = owner_path(path)
        item = {'id': identity('registration', path, line, category, expression), 'source': source(path, line), 'category': category, 'consumer_module': owner, 'owner_module': owner, 'consumer_service': service(owner), 'owner_service': service(owner), 'current_mechanism': category, 'current_atomicity': {'state': 'declaration_or_registration', 'runtime_effect': 'not_executed'}, 'target': {'kind': 'local', 'contract': 'R1', 'version': 1, 'implementation_state': 'A2_manifest_and_actual_trace_pending'}, 'owning_slice': {'composition': 'A2', 'owner': slices.get(service(owner), 'A2')}, 'verification': {'static': 'observed', 'runtime': 'not_run', 'witness': witness_paths.get(path)}, 'status': 'inventory_not_activation_allowlist', 'confidence': 'lexical_exact_not_runtime', 'expression': expression, 'class_references': sorted(set(refs or []))}
        if extra:
            item.update(extra)
        registrations.append(item)
        return item

    for path, f in scanned.items():
        consumer = owner_path(path)
        text = (ROOT / path).read_text()
        for ref in [{**r, 'kind': 'import', 'member': None} for r in f['imports']] + f['references']:
            owner = owner_class(ref['name'])
            if owner and owner != consumer:
                make_link(path, ref['line'], consumer, owner, ref['name'], ref['kind'], ref.get('member'))
        for decl in f['declarations']:
            category = None
            if decl['name'].endswith('ServiceProvider') or 'ServiceProvider' in text and decl['kind'] == 'class':
                category = 'provider_class'
            elif '/Jobs/' in path or decl['name'].endswith('Job'):
                category = 'job_class'
            elif '/Events/' in path and 'DomainEvent' in text:
                category = 'event_class'
            elif '/Policies/' in path or decl['name'].endswith('Policy'):
                category = 'policy_class'
            elif '/Console/' in path and decl['name'].endswith('Command'):
                category = 'command_class'
            elif '/Fsm/' in path and decl['name'].endswith('Machine'):
                category = 'fsm_definition'
            if category:
                registration(path, decl['line'], category, decl['name'], [decl['name']], {'queue_interface_declared': any(r['name'].endswith('\\ShouldQueue') for r in f['references'])} if category == 'job_class' else None)
        symbols = collections.defaultdict(set)
        for symbol in f['typed_symbols']:
            symbols[symbol['variable'].lstrip('$')].add(symbol['name'])
        for call in f['calls']:
            name, receiver, expression = call['name'], call['receiver'], call['expression']
            refs = [r['name'] for r in f['references'] if call['line'] <= r['line'] <= call['end_line']]
            matches = re.match(r'\$this->(\w+)->$', receiver)
            if matches:
                for symbol in symbols[matches[1]]:
                    owner = owner_class(symbol)
                    if owner and owner != consumer:
                        make_link(path, call['line'], consumer, owner, symbol, 'typed_receiver_call', name, {'expression': expression, 'inference': 'same-file typed symbol; shadowing/assignment not flow analyzed'})
            chained = re.fullmatch(r'(?:\\?app|(?:\$app|\$this->app|\$container|\$this->container)->make)\((?:abstract:)?([\\\w]+)::class\)->', receiver)
            if chained:
                raw = chained[1]
                segments = raw.lstrip('\\').split('\\')
                aliases = {r['alias'].lower(): r['name'] for r in f['imports'] if r['kind'] == 'class'}
                if raw.startswith('\\'):
                    symbol = raw.lstrip('\\')
                elif segments[0].lower() in aliases:
                    symbol = '\\'.join([aliases[segments[0].lower()], *segments[1:]])
                else:
                    symbol = '\\'.join(filter(None, [f['namespace'], raw]))
                owner = owner_class(symbol)
                if owner and owner != consumer:
                    make_link(path, call['line'], consumer, owner, symbol, 'container_receiver_call', name, {'expression': expression, 'inference': 'literal class constant resolved by app/make immediately followed by member; no general receiver data-flow inference'})
            category = None
            if name in ['bind', 'bindIf', 'singleton', 'singletonIf', 'scoped', 'instance', 'extend', 'alias']:
                category = 'container_binding'
            elif (name == 'make' and re.search(r'(?:\$app|\$this->app|\$this->container|\$container|app\(\))->$', receiver)) or (name in ['resolve', 'app'] and not receiver):
                category = 'container_resolution'
            elif name in ['register', 'registerCreation', 'registerStatusWriteBypass', 'registerScope', 'registerParents', 'registerErasure', 'registerAll']:
                category = ('settings_callback' if name in ['registerScope', 'registerParents'] else 'lifecycle_registration' if name == 'registerErasure' or 'retentionBasis' in expression or re.search(r'policy\s*:', expression) else 'fsm_registration' if name in ['registerCreation', 'registerStatusWriteBypass'] or 'subjectType' in expression else 'registry_registration')
            elif name in ['loadRoutesFrom', 'loadMigrationsFrom', 'commands', 'withCommands', 'withRouting', 'withMiddleware', 'withExceptions', 'booted', 'afterResolving', 'resolving', 'rebinding', 'beforeExecuting', 'mergeConfigFrom']:
                category = 'provider_callback' if name in ['booted', 'afterResolving', 'resolving', 'rebinding', 'beforeExecuting'] else 'composition_' + name
            elif name in ['morphMap', 'enforceMorphMap']:
                category = 'morph_map'
            elif name in ['policy', 'guessPolicyNamesUsing', 'define', 'before', 'after'] and 'Gate' in receiver:
                category = 'gate_policy'
            elif name in ['listen', 'subscribe']:
                category = 'event_listener'
            elif name in ['command', 'job', 'call'] and ('ServiceProvider' in path or path == 'routes/console.php' or 'chedule' in receiver):
                category = 'schedule'
            elif name in ['dispatch', 'dispatchSync', 'dispatchAfterResponse', 'dispatchNow', 'push', 'later']:
                category = 'job_dispatch_call' if any(symbol in queue_classes for symbol in refs) else 'event_dispatch_call' if re.search(r'\$this->events->$', receiver) and 'Illuminate\\Contracts\\Events\\Dispatcher' in symbols.get('events', set()) else 'dispatch_call_candidate'
            elif name in ['belongsTo', 'hasOne', 'hasMany', 'belongsToMany', 'morphTo', 'morphMany', 'morphOne', 'morphToMany', 'hasManyThrough', 'hasOneThrough']:
                category = 'model_relation'
            elif ('routes' in path.lower() or 'Route::' in receiver) and name in ['get', 'post', 'put', 'patch', 'delete', 'any', 'match', 'group', 'resource', 'apiResource', 'middleware']:
                category = 'route'
            elif name in ['observe', 'creating', 'created', 'updating', 'updated', 'deleting', 'deleted', 'saved', 'saving']:
                category = 'model_callback'
            elif name in ['class_exists', 'is_subclass_of'] and ('$' in expression):
                category = 'dynamic_class_probe'
            if category:
                registration(path, call['line'], category, expression, refs, {'end_line': call['end_line']})
                if category in ['container_binding', 'container_resolution', 'model_relation']:
                    for symbol in sorted(set(refs)):
                        owner = owner_class(symbol)
                        if owner and owner != consumer:
                            make_link(path, call['line'], consumer, owner, symbol, category + '_call', name, {'expression': expression})
                framework_alias = category == 'container_resolution' and re.search(r"\bmake\s*\(\s*'(?:router|events|config|cache|files|db|log|auth)'\s*\)", expression)
                dynamic_argument = category in ['container_resolution', 'dynamic_class_probe'] and not re.match(r"^(?:abstract\s*:\s*)?[\\\w]+\s*::\s*class(?:\s*,|$)", call['arguments']) and (call['arguments'].startswith('$') or '::' in call['arguments'])
                if category in ['container_resolution', 'dynamic_class_probe', 'registry_registration', 'fsm_registration', 'lifecycle_registration', 'settings_callback'] and (dynamic_argument or not refs and '$' in expression) and not framework_alias:
                    dynamic.append({'source': source(path, call['line']), 'category': category, 'expression': expression, 'consumer_module': consumer, 'owner_service': service(consumer), 'owning_slice': 'A2', 'witness': witness_paths.get(path), 'status': 'witnessed_dynamic_path_actual_trace_pending' if path in witness_paths else 'open_manual_attribution'})
        for operation in f['dynamic_operations']:
            registration(path, operation['line'], operation['kind'], operation['expression'])
            if operation['kind'] != 'dynamic_class_name':
                dynamic.append({'source': source(path, operation['line']), 'category': operation['kind'], 'expression': operation['expression'], 'consumer_module': consumer, 'owner_service': service(consumer), 'owning_slice': 'A2', 'witness': witness_paths.get(path), 'status': 'witnessed_dynamic_path_actual_trace_pending' if path in witness_paths else 'open_manual_attribution'})
        if path.startswith('config/'):
            registration(path, 1, 'config_file', path, [r['name'] for r in f['references']])
        if path == 'bootstrap/providers.php':
            for ref in f['references']:
                if ref['kind'] == 'class_constant':
                    registration(path, ref['line'], 'root_provider_registration', ref['name'], [ref['name']])

    event_schemas = []
    handler_by_key = {}
    event_documents = {}
    for path in safe_files('Modules', '.json'):
        if path.endswith('/resources/events-registry.json'):
            document = read(path)
            event_documents[path] = document
            for key, cls in document.get('handlers', {}).items():
                handler_by_key[key] = (owner_path(path), cls, path)
    for path, document in event_documents.items():
        text = (ROOT / path).read_text()
        owner = owner_path(path)
        for key, cls in document.get('handlers', {}).items():
            line = text[:text.index(json.dumps(key))].count('\n') + 1
            registration(path, line, 'event_handler_metadata', key, [cls], {'consumer_key': key, 'handler_class': cls})
        for event in document.get('events', []):
            line = text[:text.index(json.dumps(event['name']))].count('\n') + 1
            schema = {k: v for k, v in event.items() if k not in ['class', 'emitters', 'subscribers']}
            event_schemas.append({'source': source(path, line), 'schema': schema})
            registration(path, line, 'event_schema_metadata', event['name'], [event['class']], {'metadata': schema, 'emitter_modules': event.get('emitters', []), 'consumer_keys': event.get('subscribers', [])})
            for key in event.get('subscribers', []):
                if key not in handler_by_key:
                    dynamic.append({'source': source(path, line), 'category': 'event_subscription', 'expression': key, 'consumer_module': 'unresolved', 'owner_service': service(owner), 'owning_slice': 'B1', 'witness': None, 'status': 'open_manual_attribution'})
                    continue
                consumer, cls, handler_path = handler_by_key[key]
                make_link(path, line, consumer, owner, event['class'], 'event_subscription', details={'event': event['name'], 'schema_version': event['schema_version'], 'consumer_key': key, 'handler_source': source(handler_path), 'handler_class': cls})
    for package in packages_doc['packages']:
        for p in package.get('provider_files', []):
            if p['path'] in scanned:
                registration(p['path'], 1, 'package_provider_registration', p['class'], [p['class']], {'package': package['id'], 'consumer_profiles': package.get('consumer_profiles', []), 'discovery_state': 'composer_discovery_current_A2_explicit_pending'})
        if package.get('aliases'):
            registration('composer.lock', 1, 'package_alias_metadata', json.dumps(package['aliases']), [], {'package': package['id'], 'consumer_profiles': package.get('consumer_profiles', [])})

    # Expand witnessed constructed catalog names without class_exists/autoload.
    notification_loader = 'Modules/Notifications/src/Application/Categories/RegisterModuleCategories.php'
    for cls, decl in declarations.items():
        if cls.endswith('\\Infrastructure\\Notifications\\RegisterCategories'):
            owner = owner_class(cls)
            if owner and owner != 'Notifications':
                make_link(notification_loader, 20, 'Notifications', owner, cls, 'dynamic_catalog_member', 'register', {'input_origin': 'module namespace + fixed registrar suffix', 'definition': source(decl['path'], decl['line']), 'witness': 'W-NOTIFICATION-CATEGORIES', 'execution': 'candidate membership; not runtime invocation proof'})
    lifecycle_loader = 'Modules/Platform/src/Infrastructure/Lifecycle/PersonalDataCatalog.php'
    for path, f in scanned.items():
        if path.startswith('Modules/') and any(r['kind'] == 'attribute' and r['name'] == 'Platform\\Contracts\\PersonalData' for r in f['references']):
            for decl in f['declarations']:
                owner = owner_path(path)
                if owner != 'Platform':
                    make_link(lifecycle_loader, 45, 'Platform', owner, decl['name'], 'dynamic_catalog_member', 'reflection', {'input_origin': 'all module sources with PersonalData attribute', 'definition': source(path, decl['line']), 'witness': 'W-LIFECYCLE-CATALOG', 'execution': 'candidate membership; subclass/abstract checks are not executed'})
    config_user_sites = [
        ('vendor/axioma-studio/chatom/src/Http/UserResolution/AuthUserResolver.php', 41),
    ]
    for path, line in config_user_sites:
        make_link(path, line, owner_path(path), 'Identity', 'Identity\\Domain\\Models\\User', 'config_selected_model', 'query', {'input_origin': source('config/chatom.php', 46), 'witness': 'W-CHATOM-MODEL-INPUTS', 'target_requirement': 'B2 Principal adapter; foreign User ORM excluded from community artifact'})

    for candidate in dynamic:
        attribute_dynamic(candidate, dynamic_witnesses)

    # Stable IDs collapse duplicate token observations on the same source line.
    links = sorted({x['id']: x for x in links}.values(), key=lambda x: (x['source']['path'], x['source']['line'], x['id']))
    registrations = sorted({x['id']: x for x in registrations}.values(), key=lambda x: (x['source']['path'], x['source']['line'], x['id']))
    dynamic = sorted(dynamic, key=lambda x: (x['source']['path'], x['source']['line']))
    inputs = [{'path': p, 'sha256': digest(p)} for p in sorted(paths | set(event_documents))]
    input_digest = hashlib.sha256(json.dumps(inputs, sort_keys=True).encode()).hexdigest()
    limits = ['No application/provider execution, reflection, database access or autoload.', 'Tokens resolve imports/group-use/aliases/FQN/types/attributes/class strings; PHPDoc and arbitrary constructed strings are not executable references.', 'Typed receiver inference is same-file evidence, not complete control/data-flow inference.', 'Transaction markers are file-level evidence, not proof that a foreign call shares a transaction or connection.', 'Registrations and dispatch-like calls are candidates; actual A2 traces and B/C protocol checks remain required.', 'Private installed package PHP plus published provider entrypoints are scanned; vendor internals of public packages are not claimed as a complete call graph.', 'Only explicitly enumerated kernel files are source candidates; every other Platform class and every foreign domain DTO needs an owner contract or extraction decision.']
    common = {'schema_version': 1, 'input_digest_sha256': input_digest, 'generator': 'scripts/hybrid/discover-links.py', 'generator_sources': [source(p) for p in ['scripts/hybrid/discover-links.py', 'scripts/hybrid/token-scan.php', ART + '/manual-witnesses.json']], 'authority': 'A1_inventory_not_runtime_allowlist', 'limits': limits}
    kernel_entries = []
    for relative, reason in KERNEL.items():
        cls = 'Platform\\' + relative.replace('/', '\\')
        path = 'Modules/Platform/src/' + relative + '.php'
        kernel_entries.append({'class': cls, 'source': source(path, declarations[cls]['line']), 'reason': reason, 'owner': 'kernel', 'business_logic_owner': None, 'wire_export': False if 'Named' in cls or cls.endswith('ModelSnapshot') else 'schema_review_A5', 'status': 'closed_source_candidate_A2_extraction_pending'})
    outputs = {
        'architecture/ledger/code-links.json': {**common, 'links': links, 'dynamic_candidates': dynamic},
        'architecture/manifests/registrations.json': {**common, 'registrations': registrations, 'event_schemas_without_executable_classes': event_schemas, 'a2_required_trace_fields': ['providers', 'deferred_providers', 'bindings', 'routes', 'middleware', 'commands', 'schedules', 'jobs_and_actual_dispatch', 'handlers', 'policies', 'morph_map', 'fsm', 'lifecycle', 'settings', 'migrations', 'package_providers_and_aliases', 'loaded_classes']},
        'architecture/manifests/kernel.json': {'schema_version': 1, 'authority': 'closed_technical_source_candidate_list', 'activation_status': 'A2_extraction_required', 'selection_rule': 'No product policy, foreign product class/model, owner-global catalog, or stateful service access; only explicit generic technical values, scope ports, local FSM descriptors and codecs.', 'files': kernel_entries, 'excluded_examples': ['Platform\\PlatformServiceProvider', 'Platform\\Application\\Events\\EventRegistryReader', 'Platform\\Infrastructure\\Lifecycle\\PersonalDataCatalog', 'Platform\\Infrastructure\\Settings\\EloquentScopeLevelRegistry', 'Identity\\Domain\\Models\\User', 'Files\\Domain\\Models\\File'], 'future_extractions': ['owner-local outbox/inbox/audit adapters', 'owner-local FSM engine and tenancy middleware', 'versioned wire codec and principal/scope types'], 'wildcard_permissions': [], 'verification': {'dependency_scan': 'run_by_discover_links', 'runtime': 'not_run', 'consumer_composition_matrix': 'A2_required'}},
        ART + '/inputs.json': {'schema_version': 1, 'input_digest_sha256': input_digest, 'inputs': inputs, 'catalog_inputs': [source('architecture/manifests/' + f + '.json') for f in ['modules', 'profiles', 'packages']]},
        ART + '/summary.json': {'schema_version': 1, 'files_scanned': len(scanned), 'source_declarations': len(declarations), 'links': len(links), 'registrations': len(registrations), 'link_kinds': dict(sorted(collections.Counter(x['current_mechanism'] for x in links).items())), 'registration_categories': dict(sorted(collections.Counter(x['category'] for x in registrations).items())), 'target_kinds': dict(sorted(collections.Counter(x['target']['kind'] for x in links).items())), 'links_outside_declared_dag': sum(not x['declared_module_edge'] for x in links if x['consumer_module'] in modules and x['owner_module'] in modules), 'kernel_files': len(kernel_entries), 'event_schemas': len(event_schemas), 'event_handlers': len(handler_by_key), 'dynamic_candidates': len(dynamic), 'open_manual_attributions': sum(x['status'] == 'open_manual_attribution' for x in dynamic), 'acceptance': 'pending_independent_review_and_dynamic_attribution', 'runtime_tests': 'not_run'},
    }
    # A lexical reference inside the closed list must not import another domain or nonlisted Platform code.
    for entry in kernel_entries:
        f = scanned[entry['source']['path']]
        for ref in f['imports'] + f['references']:
            owner = owner_class(ref['name'])
            if owner in modules and ref['name'] not in kernel_classes:
                raise ValueError('Kernel dependency outside closed list: ' + entry['class'] + ' -> ' + ref['name'])
    failures = []
    for path, value in outputs.items():
        serialized = json.dumps(value, ensure_ascii=False, indent=2) + '\n'
        if args.check:
            if not (ROOT / path).exists() or (ROOT / path).read_text() != serialized:
                failures.append(path)
        else:
            (ROOT / path).parent.mkdir(parents=True, exist_ok=True)
            (ROOT / path).write_text(serialized)
    if failures:
        print('STALE: ' + ', '.join(failures), file=sys.stderr)
        return 1
    print(json.dumps(outputs[ART + '/summary.json'], ensure_ascii=False))
    if args.strict and strict_attribution_errors(links, dynamic):
        print('A1 ACCEPTANCE FAIL: open manual dynamic attribution; generation success is not acceptance.', file=sys.stderr)
        return 2
    return 0

if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', default='php')
    parser.add_argument('--check', action='store_true', help='Compare generated evidence without writes.')
    parser.add_argument('--strict', action='store_true', help='Fail A1 acceptance when manual dynamic attribution remains open (use with --check).')
    sys.exit(run(parser.parse_args()))

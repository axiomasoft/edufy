#!/usr/bin/env python3
"""A1 static data discovery. Never boots Laravel or opens a database.

This is a bounded source extractor, NOT a PHP/SQL interpreter. Expressions it
cannot resolve are retained. Reviewed dynamic families are hash-bound metadata;
adding an unknown creating expression makes generation/check fail closed.
"""
from __future__ import annotations

import argparse
from collections import Counter
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
PLAN = Path('plans/2026.10.08-№2-EDUFY-HYBRID')
ART = PLAN / 'artifacts/A1/data'
MANIFEST = Path('architecture/manifests/data-ownership.json')
LEDGER = Path('architecture/ledger/data-links.json')
PACKAGES = {'azguard-core': 'loaded', 'azguard-context': 'published_only_not_loaded', 'chatom': 'loaded_and_publishable'}


def digest(value):
    return hashlib.sha256(value.encode()).hexdigest()


def read(path):
    path = Path(path)
    absolute = ROOT / path
    if absolute.is_symlink() or not absolute.resolve().is_relative_to(ROOT):
        raise ValueError(f'External/symlink input forbidden: {path}')
    return absolute.read_text()


def evidence(path, text, offset=0):
    return {'path': str(path), 'line': text.count('\n', 0, offset) + 1, 'sha256': digest(text)}


def imported_names(text):
    result = {}
    for match in re.finditer(r'^use\s+(?!function\s|const\s)([^;]+);', text, re.M):
        clause = match[1].strip()
        if '{' in clause:
            prefix, rest = clause.split('{', 1)
            names = [prefix + part.strip() for part in rest.rstrip('}').split(',')]
        else:
            names = clause.split(',')
        for name in names:
            parts = re.split(r'\s+as\s+', name.strip())
            fqn = parts[0].strip('\\ ')
            result[parts[-1] if len(parts) == 2 else fqn.split('\\')[-1]] = fqn
    return result


def balanced(text, start, opening='(', closing=')'):
    """Return closing offset, respecting quoted strings and nested delimiters."""
    depth, quote, escaped, comment = 0, None, False, None
    for i in range(start, len(text)):
        c = text[i]
        if comment:
            if comment == 'line' and c == '\n' or comment == 'block' and text[max(0, i-1):i+1] == '*/':
                comment = None
            continue
        if quote:
            if escaped:
                escaped = False
            elif c == '\\':
                escaped = True
            elif c == quote:
                quote = None
            continue
        if text[i:i+2] in ('//', '/*'):
            comment = 'line' if text[i:i+2] == '//' else 'block'
            continue
        if c in "'\"":
            quote = c
        elif c == opening:
            depth += 1
        elif c == closing:
            depth -= 1
            if depth == 0:
                return i
    raise ValueError('Unbalanced expression')


def arguments(text):
    depth, quote, escaped, start, result = 0, None, False, 0, []
    for i, c in enumerate(text):
        if quote:
            if escaped:
                escaped = False
            elif c == '\\':
                escaped = True
            elif c == quote:
                quote = None
        elif c in "'\"":
            quote = c
        elif c in '([{':
            depth += 1
        elif c in ')]}':
            depth -= 1
        elif c == ',' and depth == 0:
            result.append(text[start:i].strip())
            start = i + 1
    result.append(text[start:].strip())
    return result


def calls(text, pattern):
    for match in re.finditer(pattern + r'\s*\(', text):
        start = match.end() - 1
        end = balanced(text, start)
        yield match, arguments(text[start + 1:end]), end


class Resolver:
    def __init__(self, text, models, config):
        self.text, self.models, self.config = text, models, config
        self.imports = imported_names(text)
        ns = re.search(r'namespace\s+([^;]+);', text)
        self.namespace = ns[1] if ns else ''
        self.variables = {}
        for match in re.finditer(r'(\$\w+)\s*=\s*([^;\n]+);', text):
            self.variables.setdefault(match[1], match[2])
        self.methods = {}
        for match in re.finditer(r'function\s+(\w+)\([^)]*\)(?:\s*:\s*\w+)?\s*\{\s*return\s+([^;]+);', text):
            self.methods[match[1]] = match[2]
        self.sql_variables = {}
        for match in re.finditer(r'(\$\w+)\s*=\s*<<<[\'\"]?(\w+)[\'\"]?\s*\n(.*?)^\s*\2\s*;', text, re.M | re.S):
            self.sql_variables[match[1]] = match[3]

    def model(self, name):
        name = name.lstrip('\\')
        head, *tail = name.split('\\')
        fqn = self.imports.get(head, head if '\\' in name else self.namespace + '\\' + head)
        if tail and head in self.imports:
            fqn += '\\' + '\\'.join(tail)
        elif tail:
            fqn = name
        return self.models.get(fqn)

    def resolve(self, expression, depth=0):
        if depth > 12:
            return None
        expr = expression.strip().strip('{}')
        expr = re.sub(r'^(?:table|name|entity):\s*', '', expr)
        expr = re.sub(r'^\(string\)\s*', '', expr)
        if re.fullmatch(r"['\"][a-z_][a-z0-9_]*['\"]", expr):
            return expr[1:-1]
        new = re.fullmatch(r'\(?new\s+([\\\w]+)(?:\(\))?\)?->getTable\(\)', expr)
        if new:
            model = self.model(new[1])
            return model['table'] if model else None
        method = re.fullmatch(r'\$this->(\w+)\(\)', expr)
        if method and method[1] in self.methods:
            return self.resolve(self.methods[method[1]], depth + 1)
        config = re.match(r"config\((?:key:\s*)?['\"]([^'\"]+)['\"]", expr)
        if config:
            return self.config.get(config[1])
        arr = re.match(r"\$t\[['\"]([^'\"]+)['\"]\]", expr)
        if arr:
            return self.config.get('az-guard.table_names.' + arr[1])
        panel = re.fullmatch(r"\$panel->table\(['\"]([^'\"]+)['\"]\)", expr)
        if panel:
            return self.config.get('chatom.table_names.' + panel[1])
        if expr in self.variables:
            return self.resolve(self.variables[expr], depth + 1)
        return None

    def interpolate(self, text):
        text = re.sub(r'\{(\$this->\w+\(\)|\$\w+)\}', lambda m: self.resolve(m[1]) or m[0], text)
        # Concatenated getTable()/literal table names in SQL strings.
        text = re.sub(r"['\"]\s*\.\s*(\(new\s+[\\\w]+\)->getTable\(\)|\$this->\w+\(\))\s*\.\s*['\"]", lambda m: self.resolve(m[1]) or m[0], text)
        return text


def module_for(path):
    parts = Path(path).parts
    if parts[0] == 'Modules':
        return parts[1]
    if 'chatom' in parts:
        return 'Messenger'
    return 'Platform'


def tokenize_sql_sources(inputs):
    result = subprocess.run(['php', str(ROOT / 'scripts/hybrid/data-sql-scan.php')], input=json.dumps(inputs, ensure_ascii=False), text=True, capture_output=True)
    if result.returncode:
        raise ValueError('Pure PHP SQL tokenizer failed: ' + result.stderr)
    parsed = json.loads(result.stdout)
    for path, scan in parsed.items():
        raw = inputs[path].encode()
        for method in scan['methods']:
            method['start'] = len(raw[:method['start']].decode())
            method['end'] = len(raw[:method['end']].decode())
    return parsed


def reachable_migration(text, methods):
    """Keep up() and statically named same-class helpers, preserving offsets."""
    methods = {m['name']: m for m in methods}
    active, pending = set(), ['up']
    while pending:
        name = pending.pop()
        if name in active or name not in methods:
            continue
        active.add(name)
        method = methods[name]
        body = text[method['start']:method['end']]
        pending += [m[1] for m in re.finditer(r'(?:\$this->|self::|static::)(\w+)\s*\(', body)]
    mask = list(text)
    for name, method in methods.items():
        if name not in active:
            for offset in range(method['start'], method['end']):
                if mask[offset] != '\n':
                    mask[offset] = ' '
    return ''.join(mask), sorted(active)


def run():
    catalog = json.loads(read(PLAN / 'service-catalog.json'))
    profiles = {p['id']: p for p in catalog['profiles']}
    services = {m: p['id'] for p in catalog['profiles'] for m in p['modules']}
    sources = sorted(p.relative_to(ROOT) for p in (ROOT / 'Modules').glob('*/src/**/*.php'))
    migrations = sorted(p.relative_to(ROOT) for p in (ROOT / 'Modules').glob('*/database/migrations/*.php'))
    migrations += sorted(p.relative_to(ROOT) for p in (ROOT / 'database/migrations').glob('*.php'))
    for package in PACKAGES:
        migrations += sorted(p.relative_to(ROOT) for p in (ROOT / f'vendor/axioma-studio/{package}/database/migrations').glob('*.php'))
    inputs = {str(p): read(p) for p in sorted(set(sources + migrations))}
    config = {}
    manual = json.loads(read(ART / 'manual-attribution.json')) if (ROOT / ART / 'manual-attribution.json').exists() else {'rules': []}
    config_paths = ['config/az-guard.php', 'vendor/axioma-studio/chatom/config/chatom.php', 'config/chatom.php',
                    'vendor/axioma-studio/azguard-context/config/az-guard-context.php']
    for path in config_paths:
        text = read(path)
        inputs[path] = text
        section = re.search(r"'table_names'\s*=>\s*\[(.*?)\]", text, re.S)
        prefix = 'chatom' if 'chatom' in path else 'az-guard-context' if 'azguard-context' in path else 'az-guard'
        if not section:
            continue
        for key, value in re.findall(r"'([^']+)'\s*=>\s*'([^']+)'", section[1]):
            config[prefix + '.table_names.' + key] = value
    for package_path in ['vendor/axioma-studio/azguard-context/config/az-guard-context.php',
                         'vendor/axioma-studio/chatom/src/Schema/PanelTablesBuilder.php',
                         'vendor/axioma-studio/chatom/src/Models/Channels/Channel.php',
                         'config/chatom.php', 'config/database.php']:
        inputs[package_path] = read(package_path)
    for package in PACKAGES:
        provider = {'chatom': 'ChatomServiceProvider.php', 'azguard-core': 'AzGuardServiceProvider.php', 'azguard-context': 'AzGuardContextServiceProvider.php'}[package]
        path = f'vendor/axioma-studio/{package}/src/{provider}'
        inputs[path] = read(path)
    models = {}
    for path in sources:
        text = inputs[str(path)]
        table = re.search(r"#\[Table\(\s*(?:name:\s*)?['\"]([^'\"]+)['\"]", text)
        if not table:
            table = re.search(r"(?:protected|public)\s+(?:\??string\s+)?\$table\s*=\s*['\"]([^'\"]+)['\"]", text)
        if table:
            ns = re.search(r'namespace\s+([^;]+);', text)
            cls = re.search(r'\bclass\s+(\w+)', text)
            if ns and cls:
                models[ns[1] + '\\' + cls[1]] = {'table': table[1], 'module': module_for(path), 'source': evidence(path, text, table.start())}
    package_model = 'vendor/axioma-studio/chatom/src/Models/Channels/Channel.php'
    models['Chatom\\Models\\Channels\\Channel'] = {'table': config['chatom.table_names.channels'], 'module': 'Messenger', 'source': evidence(package_model, inputs[package_model], inputs[package_model].index('function getTable'))}
    for package in PACKAGES:
        for path in sorted((ROOT / f'vendor/axioma-studio/{package}/src/Models').rglob('*.php')):
            path = path.relative_to(ROOT); text = read(path); inputs[str(path)] = text
            ns = re.search(r'namespace\s+([^;]+);', text)
            cls = re.search(r'^(?:(?:final|abstract)\s+)?class\s+(\w+)', text, re.M)
            if not (ns and cls):
                continue
            table = re.search(r"Config::table\('([^']+)'\)", text)
            if table:
                name = config['chatom.table_names.' + table[1]]
            else:
                table = re.search(r'Config::(roles|modelHasScopes|rolePermissions|directGrants)Table\(', text)
                if table:
                    key = {'roles': 'roles', 'modelHasScopes': 'model_has_scopes', 'rolePermissions': 'role_permissions', 'directGrants': 'direct_grants'}[table[1]]
                    name = config['az-guard.table_names.' + key]
                elif cls[1] == 'ContextRole':
                    table = re.search(r"'az_guard_context_roles'", text); name = 'az_guard_context_roles'
                elif package == 'azguard-core' and cls[1] in ('Role', 'ModelHasScope'):
                    table = cls
                    name = 'roles' if cls[1] == 'Role' else 'model_has_scopes'
                else:
                    continue
            if table:
                models[ns[1] + '\\' + cls[1]] = {'table': name, 'module': module_for(path), 'source': evidence(path, text, table.start())}
    objects, records, candidates, links, errors = {}, [], [], [], []
    token_scans = tokenize_sql_sources(inputs)

    def add_object(name, kind, module, source, **extra):
        key = f'{kind}:{name}'
        if key in objects:
            if objects[key]['owner_module'] != module:
                errors.append(f'Conflicting ownership {key}: {module}')
            if source not in objects[key]['creation_sources']:
                objects[key]['creation_sources'].append(source)
            return key
        service = services[module]
        objects[key] = {'id': key, 'name': name, 'kind': kind, 'owner_module': module,
                        'owner_service': service, 'schema': profiles[service]['schema'],
                        'current_schema': 'connection search_path; no live DB inspected',
                        'creator': {'migration_owner': module, 'target_role': f'{service}_migrator'},
                        'source': source, 'creation_sources': [source], 'altering_migrations': [], 'models': [],
                        'ownership_basis': 'creating migration module; model corroboration, never prefix',
                        'owning_slice': 'A3', 'verification': ['owner fresh-install', 'real LOGIN CRUD/foreign denial'],
                        'status': 'attributed_target_not_installed', **extra}
        return key

    def target_for(consumer, owner, name, mechanism):
        if services[consumer] == services[owner]:
            return 'local', 'A3', 'retain local constraint/transaction; owning-service PostgreSQL integration'
        if owner == 'Identity' and name == 'users':
            if mechanism == 'foreign_key':
                return 'K1', 'B2', 'canonical new reference + absent ID + concurrent merge; historical/auth classifications required'
            return 'API', 'B2', 'Identity principal/profile API; auth and owner membership separate from K1 new-reference guard'
        if owner == 'Files':
            return 'K2' if mechanism == 'strict_binding' else 'API', 'B3', 'prepare/bind rollback and rebind/revoke race; K2 blocked until implemented'
        if owner == 'Platform' and name in ('audit_log', 'domain_event_outbox', 'domain_event_inbox'):
            return 'local', 'B1', 'service-owned carrier rollback/replay/recipient fencing'
        return 'API', profiles[services[consumer]]['behavior_slice'], 'owner contract unavailable/authorization/version; remove foreign FK in A3'

    def link(path, offset, consumer, table, mechanism, detail=None, source_table=None):
        obj = objects.get('table:' + table)
        if not obj:
            return
        owner = obj['owner_module']
        target, slice_id, verification = target_for(consumer, owner, table, mechanism)
        src = evidence(path, inputs[str(path)], offset)
        key = f'{path}:{src["line"]}:{mechanism}:{source_table}:{table}'
        links.append({'id': 'data-' + digest(key)[:16], 'source': src, 'consumer_module': consumer,
                      'owner_module': owner, 'consumer_service': services[consumer], 'owner_service': services[owner],
                      'source_object': source_table, 'owner_object': 'table:' + table,
                      'current_mechanism': mechanism, 'current_atomicity':
                      'database statement/constraint within caller transaction' if mechanism in ('foreign_key', 'check', 'strict_binding') else
                      'caller transaction only when explicitly opened; static reference does not prove a transaction',
                      'target': target, 'contract_version': 'planned-v1', 'owning_slice': slice_id,
                      'verification': [verification], 'status': 'classified_target_pending',
                      'confidence': 'bounded_static_reference', 'detail': detail})

    contexts = {}
    for path in migrations:
        text = inputs[str(path)]
        module = module_for(path)
        resolver = Resolver(text, models, config)
        # PHP token method boundaries include reachable helpers after down().
        up, active_methods = reachable_migration(text, token_scans[str(path)]['methods'])
        expanded = resolver.interpolate(up)
        record = {'path': str(path), 'sha256': digest(text), 'module': module, 'service': services[module],
                  'origin': 'module' if str(path).startswith('Modules/') else 'root' if str(path).startswith('database/') else 'package',
                  'load_state': PACKAGES.get(path.parts[2], 'module_or_root_discovery') if path.parts[0] == 'vendor' else 'module_or_root_discovery',
                  'creates': [], 'alters': [], 'references': [], 'candidates': []}
        record['up_reachable_methods'] = active_methods
        if record['origin'] == 'package':
            package = path.parts[2]
            provider = {'chatom': 'ChatomServiceProvider.php', 'azguard-core': 'AzGuardServiceProvider.php', 'azguard-context': 'AzGuardContextServiceProvider.php'}[package]
            provider_path = f'vendor/axioma-studio/{package}/src/{provider}'
            provider_text = inputs[provider_path]
            needle = "'azguard-context-migrations'" if package == 'azguard-context' else 'loadMigrationsFrom'
            record['load_evidence'] = evidence(provider_path, provider_text, provider_text.index(needle))
            record['applied_state'] = 'not_inspected_source_inventory_only'
        blocks = []
        for match, args, end in calls(up, r'Schema::(?:create|table)'):
            name = resolver.resolve(args[0])
            operation = 'create' if '::create' in match[0] else 'alter'
            source = evidence(path, text, match.start())
            if name:
                blocks.append((match.start(), end, name))
                record['creates' if operation == 'create' else 'alters'].append('table:' + name)
                if operation == 'create':
                    add_object(name, 'table', module, source)
                    block = up[match.start():end]
                    for seq in re.finditer(r'\$table->(?:id|bigIncrements|increments)\(\s*(?:[\'\"]([^\'\"]+)[\'\"])?', block):
                        column = seq[1] or 'id'
                        add_object(f'{name}_{column}_seq', 'sequence', module, evidence(path, text, match.start() + seq.start()),
                                   parent_object='table:' + name, derivation='PostgreSQL implicit identity/serial name; verify actual name in A3 catalog')
            else:
                candidates.append({'source': source, 'kind': 'unresolved_schema_' + operation, 'expression': args[0], 'owner_module': module, 'status': 'unresolved'})
                record['candidates'].append(source)
        # Chatom delegates its seven default tables to a schema builder.
        for match in re.finditer(r"->createTable\(panel:\s*\$this->panel\(\),\s*entity:\s*'([^']+)'", up):
            name = config['chatom.table_names.' + match[1]]
            key = add_object(name, 'table', module, evidence(path, text, match.start()), ownership_basis='Chatom shipped default PanelTablesBuilder; Messenger owns community messaging', delegated_builder='vendor/axioma-studio/chatom/src/Schema/PanelTablesBuilder.php')
            record['creates'].append(key)
        for match in re.finditer(r'CREATE\s+(?:OR\s+REPLACE\s+)?(TABLE|SEQUENCE|FUNCTION|VIEW|(?:CONSTRAINT\s+)?TRIGGER|EXTENSION)\s+(?:IF\s+NOT\s+EXISTS\s+)?([a-z_][a-z0-9_]*|\{[^}]+\}|%s)', expanded, re.I):
            kind, name = match[1].lower().replace('constraint ', ''), match[2]
            source = evidence(path, text, min(match.start(), len(text)))
            # Interpolation changes columns, not newlines: derive original line.
            source['line'] = expanded.count('\n', 0, match.start()) + 1
            if name.startswith(('{', '%')):
                candidates.append({'source': source, 'kind': 'dynamic_' + kind, 'expression': name, 'owner_module': module, 'status': 'needs_manual_attribution'})
                record['candidates'].append(source)
                continue
            parent = None
            if kind == 'trigger':
                tail = expanded[match.end():]
                on = re.search(r'\bON\s+([a-z_][a-z0-9_]*|%s)', tail[:450], re.I)
                if on and on[1] == '%s':
                    candidates.append({'source': source, 'kind': 'dynamic_trigger', 'expression': 'pg_constraint foreign keys to users -> idt_canonical_reference', 'owner_module': module, 'status': 'needs_manual_attribution'})
                    continue
                elif on:
                    parent = 'table:' + on[1]
                    name = on[1] + '.' + name
            if kind == 'extension':
                module = 'Platform'
            key = add_object(name, kind, module, source, **({'parent_object': parent} if parent else {}))
            record['creates'].append(key)
            module = module_for(path)
        for match in re.finditer(r'ALTER\s+TABLE\s+([a-z_][a-z0-9_]*)', expanded, re.I):
            record['alters'].append('table:' + match[1])
        contexts[str(path)] = (resolver, up, expanded, blocks)
        records.append(record)

    raw_sql_calls = []
    raw_methods = {'statement', 'unprepared', 'selectOne', 'affectingStatement', 'exec'}
    db_methods = {'select', 'cursor', 'insert', 'update', 'delete', 'raw'}
    for path, scan in token_scans.items():
        if not (path.startswith('Modules/') or path in {str(p) for p in migrations} or path.endswith('PanelTablesBuilder.php')):
            continue
        text = inputs[path]
        active_text = contexts[path][1] if path in contexts else text
        resolver = Resolver(text, models, config)
        connection_variables = re.findall(r'(\$\w+)\s*=\s*DB::connection\s*\(', text)
        lines, active_lines = text.splitlines(True), active_text.splitlines(True)
        for call in scan['calls']:
            receiver = call['receiver'] or ''
            static_alias = receiver.split('::', 1)[0]
            db_receiver = ('DB::' in receiver or resolver.imports.get(static_alias) == 'Illuminate\\Support\\Facades\\DB'
                           or any(receiver.startswith(var + '->') for var in connection_variables))
            sql_argument = bool(re.search(r'\b(?:SELECT|INSERT\s+INTO|DELETE\s+FROM|UPDATE|ALTER|CREATE|DROP)\b', call['arguments'], re.I))
            if call['name'] not in raw_methods and not (call['name'] in db_methods and (db_receiver or sql_argument)):
                continue
            start, end = call['line'] - 1, call['end_line']
            excerpt = ''.join(active_lines[start:end])
            if not excerpt.strip():
                continue
            expanded = resolver.interpolate(excerpt)
            statement_var = re.sub(r'^(?:query|sql)\s*:\s*', '', call['arguments']).strip()
            if statement_var in resolver.sql_variables:
                expanded = resolver.interpolate(resolver.sql_variables[statement_var])
            expanded = re.sub(r'--[^\n]*', '', expanded)
            source = evidence(path, text); source['line'] = call['line']
            raw = {'source': source, 'method': call['name'], 'receiver': receiver, 'expression': call['arguments'],
                   'status': 'bounded_tokenized_SQL_call', 'object_references': [], 'identifiers': []}
            for obj in list(objects.values()):
                if obj['kind'] not in ('table', 'sequence', 'function', 'view'):
                    continue
                match = re.search(r'(?<![A-Za-z0-9_])' + re.escape(obj['name']) + r'(?![A-Za-z0-9_])', expanded)
                if not match:
                    continue
                raw['object_references'].append(obj['id'])
                consumer = module_for(path); owner = obj['owner_module']
                target = 'local' if services[consumer] == services[owner] else 'K1' if obj['kind'] == 'function' and obj['name'] == 'idt_guard_canonical_reference' else 'API'
                links.append({'id': 'data-' + digest(f'{path}:{call["line"]}:raw_sql:{obj["id"]}')[:16],
                              'source': source, 'consumer_module': consumer, 'owner_module': owner,
                              'consumer_service': services[consumer], 'owner_service': services[owner],
                              'owner_object': obj['id'], 'current_mechanism': 'raw_sql_' + obj['kind'] + '_reference',
                              'current_atomicity': 'Sequence allocation is non-transactional; consumer runs on caller connection' if obj['kind'] == 'sequence' else 'SQL executes on caller connection/transaction; no implicit distributed guarantee',
                              'target': target, 'contract_version': 'planned-v1', 'owning_slice': 'B2' if target == 'K1' else 'A3',
                              'verification': ['owner object privileges and real LOGIN denial; SQL caller/transaction contract'],
                              'status': 'classified_target_pending', 'confidence': 'tokenized_call_bounded_SQL_reference',
                              'detail': call['name'] + '; includes SQL definitions and calls; EXECUTE FUNCTION/nextval/currval/setval/regclass literals retained'})
            for match in re.finditer(r'\b(?:FROM|JOIN|REFERENCES|INSERT\s+INTO|UPDATE|ALTER\s+TABLE|CREATE\s+TABLE|DROP\s+TABLE)\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?("[^"\n]*"|\{[^}]+\}|%s|[a-z_][a-z0-9_.]*|[^\s(;,]+)', expanded, re.I):
                identifier = match[1].strip('"')
                prefix = expanded[:match.start()]
                if re.search(r'(?:\bDISTINCT\s+|\bEXTRACT\s*\(\s*\w+\s+)$', prefix, re.I):
                    continue
                if identifier.startswith(('OLD.', 'NEW.')):
                    continue
                if identifier.upper() in ('ON', 'OR', 'OF', 'SET', 'SELECT', 'EACH', 'NEW', 'OLD'):
                    continue
                # Trigger event lists, PL/pgSQL loops, and function-local variables
                # are not relation identifiers. Retain builtin catalogs explicitly.
                if identifier in ('jsonb_array_elements', 'jsonb_each', 'unnest', 'generate_series') or identifier.startswith(('pg_', 'information_schema.')):
                    raw['identifiers'].append({'expression': identifier, 'classification': 'postgres_catalog_or_builtin'})
                    continue
                if 'table:' + identifier in objects:
                    raw['identifiers'].append({'expression': identifier, 'classification': 'owned_table', 'object': 'table:' + identifier})
                    continue
                raw['identifiers'].append({'expression': identifier, 'classification': 'dynamic_or_unknown'})
                candidates.append({'source': source, 'kind': 'raw_sql_table_identifier', 'expression': identifier,
                                   'owner_module': module_for(path), 'status': 'unresolved'})
            for match in re.finditer(r"\b(nextval|currval|setval)\s*\(\s*['\"]([^'\"]+)['\"]|['\"]([^'\"]+)['\"]\s*::\s*regclass|\bEXECUTE\s+FUNCTION\s+([^\s(]+)", expanded, re.I):
                name = match[2] or match[3] or match[4]
                possible = [kind + ':' + name for kind in ('table', 'sequence', 'function', 'view')]
                if not any(key in objects for key in possible) and not name.startswith('pg_'):
                    candidates.append({'source': source, 'kind': 'raw_sql_named_object', 'expression': name, 'owner_module': module_for(path), 'status': 'unresolved'})
            # A completely dynamic query cannot disappear merely because it has
            # no lexical FROM or known object name in this file.
            if not re.search(r'\b(?:SELECT|INSERT|UPDATE|DELETE|ALTER|CREATE|DROP|SHOW|SET|LOCK|WITH|REINDEX|VACUUM)\b', expanded, re.I) and re.search(r'\$\w+', call['arguments']):
                candidates.append({'source': source, 'kind': 'raw_sql_dynamic_statement', 'expression': call['arguments'], 'owner_module': module_for(path), 'status': 'unresolved'})
            raw_sql_calls.append(raw)

    # Model evidence also exposes missing creating migrations; never infer by prefix.
    for fqn, model in models.items():
        key = 'table:' + model['table']
        if fqn in manual.get('model_exclusions', {}):
            exclusion = manual['model_exclusions'][fqn]
            if exclusion['source'] != model['source']:
                errors.append(f'Stale model exclusion: {fqn}')
            model['status'] = 'excluded_analysis_fixture'
            model['exclusion'] = exclusion
            continue
        if key not in objects:
            errors.append(f'Model without creating migration: {fqn} -> {key}')
        else:
            objects[key]['models'].append({'class': fqn, **model['source']})
            if objects[key]['owner_module'] != model['module']:
                errors.append(f'Model ownership mismatch: {fqn} -> {key}')

    # Constraints carry explicit source/target tables, with local vs cross-service evidence.
    for record in records:
        path = record['path']; text = inputs[path]
        resolver, up, expanded, blocks = contexts[path]
        module = module_for(path)
        for match, args, end in calls(up, r'->(?:constrained|on)'):
            name = resolver.resolve(args[0])
            if not name or 'table:' + name not in objects:
                if 'constrained' in match[0] or 'references(' in up[max(0, match.start()-160):match.start()]:
                    candidates.append({'source': evidence(path, text, match.start()), 'kind': 'foreign_key_target', 'expression': args[0], 'owner_module': module, 'status': 'unresolved'})
                continue
            parent = next((name for start, stop, name in blocks if start <= match.start() <= stop), None)
            link(path, match.start(), module, name, 'foreign_key', up[max(0, match.start()-100):end+80].strip(), parent)
            record['references'].append('table:' + name)
        for match in re.finditer(r'\bREFERENCES\s+([a-z_][a-z0-9_]*)', expanded, re.I):
            name = match[1]
            before = expanded[:match.start()]
            parents = list(re.finditer(r'(?:ALTER|CREATE)\s+TABLE\s+([a-z_][a-z0-9_]*)', before, re.I))
            parent = parents[-1][1] if parents else None
            offset = sum(len(l) for l in text.splitlines(True)[:expanded.count('\n', 0, match.start())])
            if 'table:' + name not in objects:
                errors.append(f'Unknown SQL FK {path}: {name}')
            link(path, offset, module, name, 'foreign_key', expanded[match.start():match.start()+160].strip(), parent)
            record['references'].append('table:' + name)
        for match in re.finditer(r'\b(?:ADD\s+)?CONSTRAINT\s+([a-z_][a-z0-9_]*)\s+(CHECK|EXCLUDE|FOREIGN\s+KEY|UNIQUE)', expanded, re.I):
            before = expanded[:match.start()]
            parents = list(re.finditer(r'(?:ALTER|CREATE)\s+TABLE\s+([a-z_][a-z0-9_]*)', before, re.I))
            parent = parents[-1][1] if parents else None
            src = evidence(path, text); src['line'] = expanded.count('\n', 0, match.start()) + 1
            add_object(match[1], 'constraint', objects.get('table:' + str(parent), {}).get('owner_module', module), src,
                       constraint_kind=match[2].lower(), parent_object='table:' + parent if parent else None)
        for key in set(record['alters']):
            if key not in objects:
                errors.append(f'Unknown altered object {path}: {key}')
            else:
                objects[key]['altering_migrations'].append({'path': path, 'sha256': record['sha256']})
        for field in ('creates', 'alters', 'references'):
            record[field] = sorted(set(record[field]))

    builder_path = 'vendor/axioma-studio/chatom/src/Schema/PanelTablesBuilder.php'
    builder_text = inputs[builder_path]
    builder_resolver = Resolver(builder_text, models, config)
    for match, args, end in calls(builder_text, r'->on'):
        name = builder_resolver.resolve(args[0])
        previous_methods = list(re.finditer(r'function\s+define(\w+)\(', builder_text[:match.start()]))
        if not previous_methods:
            continue
        entity = previous_methods[-1][1].lower()
        parent = config.get('chatom.table_names.' + entity)
        # The optional extension schema builder has no installed caller/table;
        # its full source is hashed, but it is not an installed table definition.
        if parent:
            link(builder_path, match.start(), 'Messenger', name, 'foreign_key', 'Default-panel delegated builder; retain community-local FK', parent)

    # Every literal table token and resolvable model getTable call remains evidence,
    # including DML seed migrations and handwritten joins. Comments are candidates,
    # never represented as a complete executable SQL call graph.
    table_names = sorted(o['name'] for o in objects.values() if o['kind'] == 'table')
    table_pattern = re.compile(r'(?<![a-zA-Z0-9_])(' + '|'.join(re.escape(t) for t in sorted(table_names, key=len, reverse=True)) + r')(?![a-zA-Z0-9_])')
    for path in sources + migrations:
        path = str(path); text = inputs[path]; module = module_for(path)
        resolver = Resolver(text, models, config)
        for match in table_pattern.finditer(text):
            link(path, match.start(), module, match[1], 'table_token_candidate', 'Lexical candidate; includes schema names, comments and payload strings. Review before permission changes.')
        for match in re.finditer(r'\(new\s+[\\\w]+(?:\(\))?\)->getTable\(\)', text):
            name = resolver.resolve(match[0])
            if name:
                link(path, match.start(), module, name, 'model_table_resolution')
        for match in re.finditer(r'\b([\\\w]+)::(?:query|where|updateOrCreate|create)\s*\(', text):
            model = resolver.model(match[1])
            if model:
                link(path, match.start(), module, model['table'], 'model_query_reference')
        for match, args, end in calls(text, r'(?:DB::table|->(?:join|leftJoin|rightJoin))'):
            expr = re.sub(r'\s+as\s+\w+(?=[\'\"]$)', '', args[0], flags=re.I)
            name = resolver.resolve(expr)
            if name and name.startswith(('pg_', 'information_schema')):
                continue
            if name and 'table:' + name in objects:
                link(path, match.start(), module, name, 'query_builder_table', text[match.start():end+1])
            else:
                candidates.append({'source': evidence(path, text, match.start()), 'kind': 'query_table_expression', 'expression': args[0], 'owner_module': module, 'status': 'unresolved'})
        if path not in contexts:
            for match in re.finditer(r'\b(?:CREATE\s+TABLE|ALTER\s+TABLE|DROP\s+TABLE|DISABLE\s+TRIGGER|ENABLE\s+TRIGGER|DETACH\s+PARTITION|ATTACH\s+PARTITION)\b', text, re.I):
                candidates.append({'source': evidence(path, text, match.start()), 'kind': 'runtime_ddl', 'expression': text[match.start():text.find('\n', match.start())], 'owner_module': module, 'status': 'needs_manual_attribution'})

    # Framework migration repository is not supplied by a dated migration file.
    framework = 'vendor/laravel/framework/src/Illuminate/Database/Migrations/DatabaseMigrationRepository.php'
    text = read(framework); inputs[framework] = text
    source = evidence(framework, text, text.index('function createRepository'))
    add_object('migrations', 'table', 'Platform', source, ownership_basis='Laravel migration repository; service-specific deployment ledger', creator={'framework': framework, 'target_role': 'each service migrator, never runtime'}, technical_carrier=True)
    add_object('migrations_id_seq', 'sequence', 'Platform', source, parent_object='table:migrations', derivation='Laravel increments(id), PostgreSQL inferred name; A3 catalog verification')

    for rule in manual['rules']:
        path = rule['path']
        actual = digest(read(path))
        if actual != rule['sha256']:
            errors.append(f'Stale manual attribution: {path}')
    for candidate in candidates:
        matches = [r for r in manual['rules'] if r['path'] == candidate['source']['path'] and candidate['kind'] in r['kinds']
                   and (candidate['kind'] not in r.get('expressions_by_kind', {}) or candidate['expression'] in r['expressions_by_kind'][candidate['kind']])]
        if len(matches) == 1:
            candidate.update({'status': 'manually_attributed', 'attribution': matches[0]['id'], 'target_objects': matches[0]['target_objects'], 'reason': matches[0]['reason'], 'owning_slice': matches[0]['owning_slice'], 'verification': matches[0]['verification']})
        else:
            errors.append(f'Unresolved candidate {candidate["source"]["path"]}:{candidate["source"]["line"]} {candidate["kind"]}: {candidate["expression"]}')

    for family in manual.get('objects', []):
        src = family['source']
        if digest(read(src['path'])) != src['sha256']:
            errors.append('Stale family evidence ' + family['name'])
        add_object(family['name'], family['kind'], family['owner_module'], src, **{k: v for k, v in family.items() if k not in ('name', 'kind', 'owner_module', 'source')})

    for raw in raw_sql_calls:
        raw['candidate_attributions'] = sorted({c['attribution'] for c in candidates if c['source'] == raw['source'] and c.get('attribution')})
    for candidate in candidates:
        if not candidate['kind'].startswith('raw_sql_'):
            continue
        for target_object in candidate.get('target_objects', []):
            if target_object not in objects:
                continue
            obj = objects[target_object]; consumer = candidate['owner_module']; owner = obj['owner_module']
            key = f'{candidate["source"]["path"]}:{candidate["source"]["line"]}:{candidate["kind"]}:{target_object}'
            links.append({'id': 'data-' + digest(key)[:16], 'source': candidate['source'],
                          'consumer_module': consumer, 'owner_module': owner, 'consumer_service': services[consumer], 'owner_service': services[owner],
                          'owner_object': target_object, 'current_mechanism': candidate['kind'],
                          'current_atomicity': 'dynamic SQL on caller connection; maintenance transaction/checkpoint protocol per attributed source',
                          'target': 'local' if services[consumer] == services[owner] else 'API',
                          'contract_version': 'planned-v1', 'owning_slice': candidate['owning_slice'], 'verification': candidate['verification'],
                          'status': 'classified_target_pending', 'confidence': 'hash_bound_manual_expression_attribution',
                          'detail': candidate['reason'], 'attribution': candidate['attribution']})

    # Preserve each registration that FK-catalog discovery can currently find.
    canonical_path = 'Modules/Identity/database/migrations/2026_09_27_120000_add_canonical_account_resolution.php'
    canonical_source = evidence(canonical_path, inputs[canonical_path], inputs[canonical_path].index("EXECUTE format('CREATE TRIGGER"))
    for item in list(links):
        if item['current_mechanism'] == 'foreign_key' and item['owner_object'] == 'table:users' and item['source_object'] and item['source_object'] != 'users' and Path(item['source']['path']).name < Path(canonical_path).name:
            parent = objects['table:' + item['source_object']]
            add_object(item['source_object'] + '.idt_canonical_reference', 'trigger', parent['owner_module'], canonical_source,
                       creator={'migration_owner': 'Identity', 'target_role': parent['owner_service'] + '_migrator'},
                       parent_object=parent['id'], function_owner='Identity', function_object='function:idt_guard_canonical_reference',
                       ownership_basis='Reference owner owns target registration; current Identity migration discovers FK catalog dynamically',
                       status='expected_dynamic_registration_not_live_catalog_verified', owning_slice='B2',
                       verification=['explicit reference registry survives cross-service FK removal', 'missing ID rejected', 'merge race and historical update', 'sessions auth writes'])

    for item in links:
        if item['owner_object'] == 'table:users':
            item['account_reference_semantics'] = {'existing_reference': 'historical alias references remain; no forced rewrite on merge', 'new_or_changed_reference': 'K1 canonical validation; explicit registry must replace FK discovery', 'authorization': 'B2 online auth and owner memberships separately; K1 is not permission'}

    for record in records:
        direct = [l['owner_object'] for l in links if l['source']['path'] == record['path'] and l['current_mechanism'] != 'table_token_candidate']
        text = inputs[record['path']]
        if 'SettingsCatalog::class' in text and '->synchronize()' in text:
            record['delegated_effect'] = {'owner_module': 'Platform', 'handler': 'Platform\\Infrastructure\\Settings\\SettingsCatalog::synchronize', 'target': 'API', 'owning_slice': 'B4', 'verification': ['owner settings registration/version snapshot contract']}
            direct += ['table:set_definitions', 'table:set_scope_levels', 'table:set_values']
        record['references'] = sorted(set(record['references'] + direct))
        record['effect'] = 'schema' if record['creates'] or record['alters'] else 'data_registration_or_seed'
        if re.search(r'function\s+up\(\)\s*:\s*void\s*\{\s*\}', text):
            record['effect'] = 'explicit_noop_marker'
            record['noop_evidence'] = evidence(record['path'], text, text.index('function up'))
        if not (record['creates'] or record['alters'] or record['references']):
            if record['effect'] != 'explicit_noop_marker':
                errors.append('Migration has no classified effect: ' + record['path'])

    # Explicit physical instances for technical carriers: a template is not shared
    # runtime DML. Admin receives technical UI/cache only, never auth sessions.
    carriers = ['cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'domain_event_outbox', 'domain_event_inbox', 'audit_log', 'migrations']
    for name in carriers:
        obj = objects['table:' + name]
        obj['technical_carrier'] = True
        obj['target_instances'] = [{'service': p['id'], 'schema': p['schema'], 'object': name,
                                    'ownership_kind': 'service_owned_technical_carrier', 'code_owner': 'kernel',
                                    'migration_owner': 'service composition technical migrations',
                                    'creator_role': p['id'] + '_migrator', 'state': 'planned_A3',
                                    'basis': 'R2/E1 per-service carrier; no business module chosen by catalog order'}
                                   for p in profiles.values() if p['id'] != 'admin' or name in ('cache', 'cache_locks', 'migrations')]
    az_names = list(config[k] for k in config if k.startswith('az-guard.table_names.')) + ['az_guard_context_roles']
    for name in az_names:
        obj = objects.get('table:' + name)
        if not obj:
            continue
        obj['ownership_basis'] = 'Legacy package carrier, Platform technical inventory stewardship; grant semantics belong to protected domain, not Identity'
        obj['schema'] = None
        obj['schema_assignment'] = 'target_instances; no universal grant schema'
        obj['grant_semantics'] = {'school': 'SchoolOrg/Contingent local membership and protected-object owner', 'government': 'Government current jurisdiction and staff', 'platform': 'Platform control-plane grants', 'other_domains': 'protected object owning module; no inherited school wildcard'}
        obj['target_instances'] = [{'service': p['id'], 'schema': p['schema'], 'object': name, 'creator_role': p['id']+'_migrator', 'semantic_owner_modules': ['SchoolOrg', 'Contingent'] if p['id'] == 'school' else p['modules'], 'state': 'B2_split_by_domain_not_shared_DML'} for p in profiles.values() if p['id'] in ('identity', 'school', 'government')]
        obj['owning_slice'] = 'B2'
        obj['status'] = 'legacy_mixed_product_grants'

    # Reviewable hand-attributed seams preserve current atomicity, not just imports.
    manual_ids = set()
    for seam in manual.get('links', []):
        if seam['id'] in manual_ids:
            errors.append('Duplicate manual seam ID: ' + seam['id'])
        manual_ids.add(seam['id'])
        path = seam['source']['path']
        if digest(read(path)) != seam['source']['sha256']:
            errors.append('Stale seam evidence ' + seam['id'])
        links.append(seam)
    for candidate in candidates:
        for target in candidate.get('target_objects', []):
            if target not in objects:
                errors.append('Manual attribution has unknown object: ' + target)
    for obj in objects.values():
        if obj.get('parent_object') and obj['parent_object'] not in objects:
            errors.append('Unknown object parent: ' + obj['id'] + ' -> ' + obj['parent_object'])
        if obj['owner_module'] not in services:
            errors.append('Unknown object owner: ' + obj['id'])
        source_path = obj['source']['path']
        if source_path.startswith('vendor/axioma-studio/'):
            obj['creator']['package'] = 'axioma-studio/' + Path(source_path).parts[2]
        if obj['kind'] == 'extension':
            obj['schema'] = None
            obj['namespace_policy'] = 'A3 deploy-time extension namespace decision; no runtime CREATE or extension ownership'
        for src in obj['creation_sources']:
            for record in records:
                if src['path'] == record['path']:
                    record['creates'] = sorted(set(record['creates'] + [obj['id']]))
        obj['availability'] = 'source-declared object; existence/applied migration state not queried'
    for item in links:
        if item['current_mechanism'] == 'foreign_key':
            item['effective_state'] = 'source-declared FK; subsequent drops/install ordering require A3 catalog reconciliation'
        for side in ('consumer', 'owner'):
            if item[side + '_module'] not in services:
                errors.append('Unknown ' + side + '_module in link: ' + item['id'])
            elif services[item[side + '_module']] != item[side + '_service']:
                errors.append('Link service ownership mismatch: ' + item['id'])
        if item.get('owner_object') not in objects:
            errors.append('Unknown linked object: ' + item['id'])
        if item['target'] not in ('local', 'API', 'event', 'kernel', 'K1', 'K2'):
            errors.append('Unknown link target: ' + item['id'])
        if not item.get('verification') or not item.get('owning_slice'):
            errors.append('Unowned link transition: ' + item['id'])
    links = sorted({item['id']: item for item in links}.values(), key=lambda item: item['id'])
    candidates.sort(key=lambda c: (c['source']['path'], c['source']['line'], c['kind']))
    summary = {'module_migrations': sum(r['origin'] == 'module' for r in records),
               'root_migrations': sum(r['origin'] == 'root' for r in records),
               'package_migrations': sum(r['origin'] == 'package' for r in records),
               'models': len(models), 'module_models': sum(m['source']['path'].startswith('Modules/') for m in models.values()),
               'excluded_analysis_fixtures': sum(m.get('status') == 'excluded_analysis_fixture' for m in models.values()),
               'objects_by_kind': dict(sorted(Counter(o['kind'] for o in objects.values()).items())),
               'links': len(links), 'foreign_keys': sum(l['current_mechanism'] == 'foreign_key' for l in links),
               'raw_sql_calls': len(raw_sql_calls),
               'candidates': len(candidates), 'unresolved_candidates': sum(c['status'] != 'manually_attributed' for c in candidates),
               'errors': sorted(set(errors))}
    manifest = {'schema_version': 1, 'authority': 'A1 static ownership target; no database deployment evidence',
                'catalog_source': str(PLAN / 'service-catalog.json'), 'discovery': summary,
                'objects': sorted(objects.values(), key=lambda o: o['id']), 'migrations': sorted(records, key=lambda r: r['path']),
                'limitations': ['Bounded PHP/SQL source extraction; not AST, runtime trace, or complete call graph.',
                                'Dynamically named partitions are explicit families; actual names require isolated PostgreSQL catalog capture in A3.',
                                'Implicit sequence names require A3 catalog verification; indexes/unnamed constraints stay in migration evidence.',
                                'Table tokens may occur in comments, payloads or tests; candidate is not proof of executed SQL.',
                                'AzGuard context migrations are published only; installed source does not prove applied schema.',
                                'K1/K2 are future capabilities; no foreign privileges are implied.']}
    inventory = {'schema_version': 1, 'inputs': [{'path': p, 'sha256': digest(t)} for p, t in sorted(inputs.items())], 'models': models, 'raw_sql_calls': raw_sql_calls, 'candidates': candidates, 'summary': summary}
    return {MANIFEST: manifest, LEDGER: {'schema_version': 1, 'links': links}, ART / 'discovery.json': inventory}, summary


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--check', action='store_true', help='Recompute in memory and reject drift/unresolved ownership; never write')
    args = parser.parse_args()
    outputs, summary = run()
    mismatch = []
    for path, value in outputs.items():
        rendered = json.dumps(value, ensure_ascii=False, indent=2) + '\n'
        if args.check:
            if not (ROOT / path).exists() or read(path) != rendered:
                mismatch.append(str(path))
        else:
            (ROOT / path).parent.mkdir(parents=True, exist_ok=True)
            (ROOT / path).write_text(rendered)
    print(json.dumps({'mode': 'check' if args.check else 'generate', **summary, 'drift': mismatch}, ensure_ascii=False, indent=2))
    return 1 if summary['errors'] or mismatch else 0


if __name__ == '__main__':
    sys.exit(main())

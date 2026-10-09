#!/usr/bin/env python3
"""Readonly source inspection and retained evidence joins; no PHP/AST execution."""
from pathlib import Path
import hashlib
import json
import re

ROOT = Path('/home/vostrikov/projects/edufy')
PLAN = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID'
OUT = PLAN / 'artifacts/A2/source-expression-availability-detail'
PEER = PLAN / 'artifacts/A2/contextual-di-executable-expression-recheck'
AUTHOR = PLAN / 'artifacts/A2/contextual-di-executable-expression-fix'

def sha(data): return hashlib.sha256(data).hexdigest()
def read(path): return json.loads(path.read_bytes())
def write(name, value): (OUT / name).write_text(json.dumps(value, ensure_ascii=False, indent=2) + '\n')

def mask(data):
    # Preserve byte positions, masking only quoted strings and comments.
    pattern = rb"'(?:\\.|[^'\\])*'|\"(?:\\.|[^\"\\])*\"|//[^\n]*|/\*[\s\S]*?\*/|\#[^\n]*"
    return re.sub(pattern, lambda m: b' ' * len(m[0]), data)

def method(path, name):
    data = (ROOT / path).read_bytes(); plain = mask(data)
    matches = list(re.finditer(rb'function\s+' + name.encode() + rb'\s*\(', plain))
    assert len(matches) == 1, (path, name)
    start = matches[0].start(); opening = plain.index(b'{', matches[0].end()); depth = 1; end = opening + 1
    while depth:
        depth += (plain[end] == 123) - (plain[end] == 125); end += 1
    namespace = re.search(rb'namespace\s+([^;]+);', data)[1].decode().strip()
    return {'path': path, 'sha256': sha(data), 'symbol': namespace + '\\' + Path(path).stem + '::' + name,
            'byte_span': [start, end], 'source_bytes': data[start:end].decode(),
            'span_derivation': 'readonly lexical inspection; future scanner must validate actual AST descriptor'}

def fragment(path, text, occurrence=0):
    data = (ROOT / path).read_bytes(); needle = text.encode()
    starts = [m.start() for m in re.finditer(re.escape(needle), data)]
    assert len(starts) > occurrence, (path, text)
    start = starts[occurrence]
    return {'path': path, 'sha256': sha(data), 'byte_span': [start, start + len(needle)], 'source_bytes': text}

C = 'vendor/laravel/framework/src/Illuminate/Container/Container.php'
A = 'vendor/laravel/framework/src/Illuminate/Foundation/Application.php'
R = 'app/Runtime/RuntimeApplication.php'
S = 'app/Runtime/RegistrationScope.php'
X = 'app/Runtime/ContextualAdmission.php'
URL = 'vendor/laravel/framework/src/Illuminate/Routing/RoutingServiceProvider.php'
LOG = 'vendor/laravel/framework/src/Illuminate/Log/Context/ContextServiceProvider.php'
ENV = 'vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/LoadConfiguration.php'

# Peer order is retained. No row is deleted, reclassified in place, or admitted.
annotations = [
 ('configure_builder', 'unsupported', 'active_resolution', 'new static::$applicationBuilder(new static($basePath))', 'mutable late-static builder class; configure not canonical bootstrap runtime entry', ['Application::configure']),
 ('provider_boot', 'finite_candidate', 'boot', "$this->call([$provider, 'boot'])", 'enabled exact provider object -> actual public instance boot method -> virtual RuntimeApplication::call -> guarded Container::call -> BoundMethod; static declaration rule is inapplicable', ['RuntimeApplication::bootProvider', 'Application::bootProvider', 'RuntimeApplication::call']),
 ('binding_factory', 'finite_candidate', 'active_resolution', '$concrete($this, $this->getLastParameterOverride())', 'canonical recipe registration -> strict original binding Closure -> entered resolution frame -> consumed one-shot exact resolve/build claim -> parent build invocation', ['BindingAdmission::prepareRegistration', 'BindingAdmission::claimBuild', 'RuntimeApplication::build']),
 ('configure_infer', 'unsupported', 'active_resolution', 'static::inferBasePath()', 'late-static public configure caller/class not canonically proven; do not infer closed reachability from bootstrap filename', ['Application::configure']),
 ('extender_original', 'finite_candidate', 'active_resolution', '$extender($value, $app)', 'exact approved Routing url extender registration -> strict original extender ledger -> runtime wrapper capture -> source-pinned original invocation', ['RuntimeApplication::extend', 'RuntimeApplication::getExtenders', 'SourceDIAdmission::callback']),
 ('extender_immediate', 'blocked_candidate', 'register', '$closure($this->instances[$abstract], $this)', 'parent immediate branch must be dominated by runtime unresolved/url/canonical-alias/whole-instance checks; resolved or instance-installed url rejected before parent storage/effect', ['RuntimeApplication::extend', 'RuntimeApplication::assertDIIntegrity']),
 ('extender_wrapper', 'finite_candidate', 'active_resolution', '$extender($object, $this)', 'exact parent resolve -> virtual guarded getExtenders -> privately minted wrapper -> exact original url extender; wrapper is not an extra factory recipe', ['RuntimeApplication::resolve', 'RuntimeApplication::getExtenders']),
 ('environment', 'unsupported_stage_origin', 'active_resolution', 'call_user_func($this->environmentResolver, $environments)', 'real LoadConfiguration::bootstrap supplies $app->environment(...); source absent from technical stage13, inherited public setter accepts arbitrary callable', ['LoadConfiguration::bootstrap', 'RuntimeApplication::call']),
 ('attribute_after', 'blocked_candidate', 'active_resolution', '$callback($attribute->newInstance(), $object, $this)', 'final runtime override validates indexed metadata and never calls parent; retain denial before attribute constructors and callbacks', ['RuntimeApplication::fireAfterResolvingAttributeCallbacks', 'RuntimeApplication::resolveDependencies']),
 ('attribute_resolver', 'blocked_candidate', 'active_resolution', '$handler($instance, $this, $parameter)', 'final runtime resolveFromAttribute override denies with no parent call; raw BoundMethod guard still mandatory before IS_INSTANCEOF', ['RuntimeApplication::resolveFromAttribute', 'RuntimeApplication::call']),
 ('method_binding', 'unsupported', 'active_resolution', 'call_user_func($this->methodBindings[$method], $instance, $this)', 'inherited bindMethod/public callMethodBinding have no finite ledger or authentic technical stage origin; unknown method binding remains denied', ['Container::bindMethod', 'Container::callMethodBinding']),
 ('late_set_instance', 'finite_candidate', 'base_bindings', 'static::setInstance($this)', 'final selected RuntimeApplication construction -> scoped parent registerBaseBindings -> inherited exact Container::setInstance declaration; requires construction-frame/caller relation, never arbitrary static class', ['RuntimeApplication::__construct', 'RuntimeApplication::registerBaseBindings', 'Container::setInstance']),
 ('late_instance_read', 'unsupported_cold_branch', 'active_resolution', 'static::$instance ??= new static', 'warm static field read and cold constructor are different effects; mutable global singleton cannot prove selected app identity from name/hash alone', ['Container::getInstance', 'Container::setInstance']),
 ('rebinding', 'finite_candidate', 'callback', '$callback($this, $instance)', 'request callback returned by exact requestRebinder during recipe08; routes callback minted by exact approved extender; authenticate active factory/extender frame and private callback table identity', ['RoutingServiceProvider::requestRebinder', 'RoutingServiceProvider::registerUrlGenerator', 'Container::rebinding', 'Container::rebound']),
 ('late_version', 'finite_candidate', 'active_resolution', 'static::VERSION', 'value fetch: exact inherited literal Application::VERSION under final selected RuntimeApplication receiver; no callback/execution grant', ['Application::version']),
 ('booted_immediate', 'finite_candidate', 'callback', '$callback($this)', 'booted registration when already booted executes immediately; registration proof/selected provider/identity/phase must precede parent::booted, then callback permit checks exact original or wrapper', ['RuntimeApplication::booted', 'RuntimeApplication::scopedCallback', 'Application::booted']),
 ('late_instance_write', 'finite_candidate', 'base_bindings', 'static::$instance = $container', 'canonical construction-frame object assignment only; null/foreign/otherapp/cold reset unknowns must deny before mutation; current inherited public setter lacks that guard', ['Container::setInstance', 'Application::registerBaseBindings']),
 ('context_factory', 'finite_candidate_zero_current_records', 'active_resolution', "($record['factory']['class'])::{$record['factory']['method']}($app)", 'selected canonical di_context record -> privately minted wrapper -> current source/provider/parameter joins -> requireOperation -> public static one RuntimeApplication factory; no invented current records', ['ContextualAdmission::register', 'SourceDIAdmission::registration']),
 ('self_building', 'blocked_candidate', 'active_resolution', "$this->call([$concrete, 'newInstance'])", 'beforeClass rejects actual SelfBuilding hierarchy before parent build branch; source hierarchy/trait/interface declaration loading still needs ordinary gate proof', ['RuntimeApplication::build', 'SourceDIAdmission::beforeClass']),
 ('before_callbacks', 'finite_candidate', 'callback', '$callback($abstract, $parameters, $this)', 'eight literal queue keys in exact RuntimeApplication constructor loop share one source closure and reject queue delivery; whole before/global maps need private committed ledger', ['RuntimeApplication::__construct', 'Container::beforeResolving', 'Container::fireBeforeCallbackArray']),
 ('resolving_callbacks', 'finite_candidate', 'callback', '$callback($object, $this)', 'exact runtime auth/view after callbacks plus ContextServiceProvider Repository console hydration callback; resolving/global/after/global tables need separate identity ledgers, empty/global is not a grant', ['RuntimeApplication::__construct', 'ContextServiceProvider::register', 'Container::resolving', 'RuntimeApplication::afterResolving']),
 ('scoped_callback', 'finite_candidate', 'callback', '$callback(...$arguments)', 'only authenticated finite callback origin -> exact minted scoped wrapper captures original callback/provider -> RegistrationScope::run with writer key; current helper accepts unbounded callable and requires strengthening', ['RuntimeApplication::scopedCallback', 'RegistrationScope::run']),
 ('callable_conversion', 'finite_candidate', 'active_resolution', 'new ReflectionFunction($callback(...))', 'first-class callable conversion, not body invocation; exact guarded RuntimeApplication::call precheck -> parent Container::getClassForCallable; unknown object/__invoke/source still denied', ['RuntimeApplication::call', 'SourceDIAdmission::beforeCallable', 'Container::getClassForCallable']),
 ('scope_writer', 'finite_candidate', 'base_bindings|runtime_init|register|boot|callback', '$callback()', 'unforgeable writer key -> exact finite runtime run sites/private literal closure or proved callback wrapper -> push phase/identity -> invocation -> finally pop; possession of public RegistrationScope object gives no writer authority', ['RuntimeApplication::__construct', 'RuntimeApplication::registerBaseBindings', 'RuntimeApplication::register', 'RuntimeApplication::bootProvider', 'RuntimeApplication::scopedCallback', 'RegistrationScope::run']),
 ('conditional_attribute', 'blocked_candidate', 'active_resolution', '($instance->condition)($this)', 'runtime resolveConcreteFromAttributes checks indexed metadata and returns null without parent; Bind/BindWhen deny before constructor/condition', ['RuntimeApplication::resolveConcreteFromAttributes']),
 ('app_callbacks', 'finite_candidate', 'callback', '$callbacks[$index]($this)', 'distinct registered/booting/booted arrays; deferred booting literal closure captures enabled provider instance; new owner callbacks require canonical record joins; guard each iteration including newly appended callbacks', ['RuntimeApplication::registerConfiguredProviders', 'Application::registerDeferredProvider', 'RuntimeApplication::booting', 'RuntimeApplication::booted', 'Application::registered', 'Application::fireAppCallbacks']),
]

analysis = read(PEER / 'technical-stage-analysis.json')
author = read(AUTHOR / 'final-technical-stage-analysis.json')
original = read(PEER / 'technical-stage-protected-expressions.json')
assert analysis['di'] == author['di']
assert len(original) == len(annotations) == 26
delta = read(AUTHOR / 'technical-stage-diagnostic-delta.json')
assert delta['old_count'] == 11 and delta['current_count'] == 26 and len(delta['added']) == 15
old = [row for row in original if row not in delta['added']]
assert len(old) == 11
rows = []
for i, (row, annotation) in enumerate(zip(original, annotations)):
    mechanism, treatment, phase, parent_text, relation, origins = annotation
    data = (ROOT / row['path']).read_bytes(); lo, hi = row['call_span']
    assert sha(data) == row['sha256'] and data[lo:hi].decode() == row['source_bytes']
    matches = [key for key, member in analysis['di']['members'].items() if member == {k:v for k,v in row.items() if k != 'source_bytes'}]
    assert len(matches) == 1
    parent = fragment(row['path'], parent_text)
    assert parent['byte_span'][0] <= lo < hi <= parent['byte_span'][1]
    sites = {key:analysis['sites'][key] for key in row['site_ids']}
    rows.append({'label': f'E{i+1:02}', 'member_id': matches[0], 'original': row,
                 'prior_inventory': 'preserved11' if row in old else 'new15',
                 'ordinary_site_joins': sites, 'parent_source_inspection': parent,
                 'mechanism': mechanism, 'proposed_treatment': treatment,
                 'phase': phase, 'runtime_process_scope': 'canonical selected runtime/process; final RuntimeApplication object; no standalone Container grant',
                 'invocation_relation': relation, 'required_origin_symbols': origins,
                 'authority_now': 'unavailable; detail only'})
write('sites26.json', rows)

origins = []
for path, names in [(R, ['__construct','registerBaseBindings','assertDIIntegrity','resolve','build','call','getExtenders','extend','register','bootProvider','scopedCallback','booting','booted','afterResolving','registerConfiguredProviders','fireAfterResolvingAttributeCallbacks','resolveDependencies','resolveFromAttribute','resolveConcreteFromAttributes']),
                    (S,['run']), (X,['register']), (C,['getClosure','bindMethod','callMethodBinding','rebinding','rebound','beforeResolving','resolving','afterResolving','fireBeforeCallbackArray','getClassForCallable','resolveEnvironmentUsing','currentEnvironmentIs','getInstance','setInstance']),
                    (A,['configure','version','registerBaseBindings','registerBaseServiceProviders','registerDeferredProvider','bootProvider','booting','booted','registered','fireAppCallbacks']),
                    (URL,['registerUrlGenerator','requestRebinder']), (LOG,['register']), (ENV,['bootstrap']),
                    ('app/Runtime/BindingAdmission.php',['prepareRegistration','enterResolution','claimBuild','finishBuild']),
                    ('app/Runtime/SourceDIAdmission.php',['beforeClass','beforeCallable','callback','guard','registration'])]:
    for name in names: origins.append(method(path,name))
write('origin-source-spans.json',origins)
for row in rows:
    row['origin_source_descriptors'] = [origin for origin in origins
        if any(origin['symbol'].endswith('\\' + symbol) for symbol in row['required_origin_symbols'])]
    assert len(row['origin_source_descriptors']) == len(row['required_origin_symbols']), row['label']
    row['recipe_ids'] = (['di.base.recipe.%02d' % i for i in range(1,19)] if row['mechanism']=='binding_factory'
        else ['di.base.recipe.08'] if row['mechanism'] in {'extender_original','extender_immediate','extender_wrapper','rebinding'}
        else ['di.base.recipe.17'] if row['mechanism']=='environment' else [])
    row['record_join'] = ('each canonical selected di_context record; currently zero' if row['mechanism']=='context_factory'
        else 'selected exact enabled provider/callback records when applicable; unknown origin denies')
write('sites26.json', rows)
recipes = read(ROOT / 'architecture/composition/runtime-di-bindings.json')
assert len(recipes['recipes']) == 18 and sum(r['replaces'] is not None for r in recipes['recipes']) == 2
recipe_rows = []
for recipe in recipes['recipes']:
    source = recipe['source']; data=(ROOT/source['path']).read_bytes(); assert sha(data)==source['sha256']
    joins = {key:r for key,r in analysis['di']['registrations'].items() if r['path']==source['path'] and r['call_span']==recipe['call_span']}
    assert len(joins)==1
    lo,hi=recipe['call_span']; recipe_rows.append({'recipe':recipe,'registration_joins':joins,'source_bytes':data[lo:hi].decode(),
        'execution_origin': 'registered original closure' if recipe['concrete_kind']=='closure' else 'exact Container::getClosure class wrapper under registration ticket'})
write('recipes18.json',recipe_rows)
write('retained-bridges.json',read(PEER/'controlled-bridges.json'))
environment = fragment(ENV,'$app->resolveEnvironmentUsing($app->environment(...))')
write('environment-origin-gap.json', {'source':environment,'in_authentic_stage_inventory':ENV in analysis['di']['files'],
    'real_product_path':'LoadRuntimeConfiguration::bootstrap -> parent LoadConfiguration::bootstrap -> environment callable setup',
    'next_join':'fresh staged AST of ENV plus selected replacement recipe17, exact final app bound method and environment setter/invocation ledger; until then deny',
    'null_resolver_assumed':False})
write('inspection-checks.json',{'cwd':str(ROOT),'repository_root':str(ROOT),'expression_rows':26,'preserved11':len(old),'new15':len(delta['added']),
    'source_bytes_sha_spans_all_match':True,'unique_members_and_exact_sites_join':True,'author_peer_di_equal':True,'recipes18_two_replacements':True,
    'actual_new_php_ast_executions':0,'actual_new_mandatory_consumer_executions':0,'new_product_boots':0,'external_research':False,
    'retained_peer_consumer_result':'RED Unresolved dynamic static DI dispatch unavailable',
    'retained_peer_report_sha256':sha((PLAN/'execution/A2-contextual-di-executable-expression-recheck.md').read_bytes()),
    'retained_peer_terminal_sha256':sha((PEER/'terminal-result.json').read_bytes()),
    'resources_created':[],'unexpected_failures':[]})
peer_index = read(PEER / 'evidence-index.json')['files']
assert len(peer_index) == 205
assert all(sha((ROOT / path).read_bytes()) == expected for path,expected in peer_index.items())
peer_terminal = read(PEER / 'terminal-result.json')
assert peer_terminal['cases'] == 19 and peer_terminal['all_exact_owned_ids_absent'] and len(peer_terminal['owned_ids']) == 15
write('accepted-peer-readback.json', {'index_entries':205,'all_hashes_authenticate':True,
    'retained_case_count':19,'retained_exact_absent_resource_ids':peer_terminal['owned_ids'],
    'cleanup_evidence':read(PEER / 'exact-owned-cleanup-absence.json'),
    'new_resource_inspection_performed':False,'scope':'accepted peer evidence authentication, no old-suite replay'})
print(json.dumps({'status':'READONLY_SOURCE_DETAIL_JOINS_PASS','rows':26,'recipes':18,'origin_spans':len(origins)}))

<?php
declare(strict_types=1);
$root = dirname(__DIR__, 5);
$base = $root.'/storage/hybrid/contextual-di-runtime-correctness-recheck/fixture';
$loader = require $base.'/vendor/autoload.php';
require $base.'/bootstrap/runtime.php';
require $base.'/tests/Unit/Runtime/ContextualAdmissionTest.php';
require $base.'/tests/Unit/Runtime/BindingAdmissionTest.php';
use App\Runtime\RuntimeApplication;
use App\Runtime\RuntimeSelection;
use RuntimeAdmissionTests\Factory;
$hash = static fn (string $path): string => hash_file('sha256', $base.'/'.$path);
if (! in_array('--reuse-fixture', $argv, true)) {
$classmap = require $base.'/vendor/composer/autoload_classmap.php';
$classmap['Platform\\Contracts\\PersonalData'] = $base.'/packages/kernel/src/Platform/Contracts/PersonalData.php';
foreach (get_declared_classes() as $class) {
    $r = new ReflectionClass($class);
    if ($r->getFileName() && str_starts_with($r->getFileName(), $base.'/')) { $classmap[$class] = $r->getFileName(); }
}
file_put_contents($base.'/vendor/composer/autoload_classmap.php', '<?php return '.var_export($classmap, true).';');
$loader->addClassMap($classmap);
$parser = (new PhpParser\ParserFactory)->createForNewestSupportedVersion();
$finder = new PhpParser\NodeFinder;
$trees = [];
$tree = static function (string $path) use ($base, $parser, &$trees): array {
    if (! isset($trees[$path])) {
        $t = new PhpParser\NodeTraverser;
        $t->addVisitor(new PhpParser\NodeVisitor\NameResolver);
        $trees[$path] = $t->traverse($parser->parse(file_get_contents($base.'/'.$path)));
    }
    return $trees[$path];
};
$prior = json_decode(file_get_contents(__DIR__.'/../contextual-di-admission-correction/finite-existing-recipes.json'), true)['recipes'];
$recipes = []; $registrations = [];
$recipeNode = static function (array $recipe) use ($tree, $finder): PhpParser\Node\Expr\MethodCall {
    $hits = $finder->find($tree($recipe['source']['path']), static function ($node) use ($recipe): bool {
        if (! $node instanceof PhpParser\Node\Expr\MethodCall || ! $node->name instanceof PhpParser\Node\Identifier || $node->name->name !== $recipe['api'] || ! isset($node->args[0])) { return false; }
        $value = $node->args[0]->value;
        $abstract = $value instanceof PhpParser\Node\Scalar\String_ ? $value->value
            : ($value instanceof PhpParser\Node\Expr\ClassConstFetch && $value->class instanceof PhpParser\Node\Name ? $value->class->toString() : null);
        return $abstract === $recipe['abstract'];
    });
    if (count($hits) !== 1) { throw new LogicException('recipe AST ambiguity '.$recipe['id']); }
    return $hits[0];
};
$project = static function (array $recipe) use ($recipeNode, $base, $hash, $tree, $finder, &$registrations): array {
    $node = $recipeNode($recipe); $recipe['source']['sha256'] = $hash($recipe['source']['path']);
    $recipe['call_span'] = [$node->getStartFilePos(), $node->getEndFilePos()+1];
    if ($recipe['concrete_kind'] === 'closure') {
        $c = $node->args[1]->value; $span = [$c->getStartFilePos(), $c->getEndFilePos()+1];
        $recipe['closure_witness'] = ['byte_span' => $span, 'start_line' => $c->getStartLine(), 'end_line' => $c->getEndLine(),
            'parameters' => array_map(static fn ($p, $i) => ['name' => $p->var->name, 'ordinal' => $i, 'variadic' => $p->variadic, 'by_reference' => $p->byRef], $c->params, array_keys($c->params)),
            'captures' => [], 'ast_sha256' => hash('sha256', substr(file_get_contents($base.'/'.$recipe['source']['path']), $span[0], $span[1]-$span[0]))];
    }
    $recipe['relay_sites'] = [];
    $containerFile = 'vendor/laravel/framework/src/Illuminate/Container/Container.php';
    foreach (($recipe['api'] === 'scoped' ? ['scoped' => 'singleton', 'singleton' => 'bind'] : ($recipe['api'] === 'singleton' ? ['singleton' => 'bind'] : [])) as $method => $relayName) {
        $decl = $finder->findFirst($tree($containerFile), static fn ($n): bool => $n instanceof PhpParser\Node\Stmt\ClassMethod && $n->name->name === $method);
        $relay = $finder->findFirst($decl->stmts, static fn ($n): bool => $n instanceof PhpParser\Node\Expr\MethodCall && $n->name instanceof PhpParser\Node\Identifier && $n->name->name === $relayName);
        $recipe['relay_sites'][] = ['path' => $containerFile, 'sha256' => $hash($containerFile), 'symbol' => 'Illuminate\\Container\\Container::'.$method,
            'byte_span' => [$relay->getStartFilePos(), $relay->getEndFilePos()+1]];
    }
    $registrations[$recipe['id']] = ['path' => $recipe['source']['path'], 'sha256' => $recipe['source']['sha256'],
        'call_span' => $recipe['call_span'], 'enclosing_symbol' => $recipe['enclosing_symbol'], 'api' => $recipe['api'], 'receiver' => '$this->app',
        'record_id' => null, 'abstract' => $recipe['abstract'], 'concrete_kind' => $recipe['concrete_kind'], 'concrete' => $recipe['concrete'],
        'closure_witness' => $recipe['closure_witness'], 'relay_sites' => []];
    return $recipe;
};
foreach ($prior as $recipe) { $recipes[] = $project($recipe); }
foreach (['inner','outer','throw','self','cross','shared'] as $slug) {
    $recipes[] = $project(['id' => 'di.test.'.$slug, 'abstract' => 'test.'.$slug, 'api' => $slug === 'shared' ? 'singleton' : 'bind',
        'concrete_kind' => 'closure', 'concrete' => null, 'lifetime' => $slug === 'shared' ? 'shared' : 'transient',
        'provider' => 'provider.test', 'phase' => 'provider_register', 'roles' => ['http'],
        'source' => ['path' => 'tests/Unit/Runtime/ContextualAdmissionTest.php'], 'enclosing_symbol' => 'RuntimeAdmissionTests\\FixtureProvider::register',
        'closure_witness' => null, 'relay_sites' => [], 'replaces' => null]);
}
$extender = $project(['id' => 'test.existing.url.extender', 'abstract' => 'url', 'api' => 'extend',
    'concrete_kind' => 'closure', 'concrete' => null, 'lifetime' => 'transient', 'provider' => 'framework.provider.Routing.RoutingServiceProvider',
    'phase' => 'provider_register', 'roles' => ['http'], 'source' => ['path' => 'vendor/laravel/framework/src/Illuminate/Routing/RoutingServiceProvider.php'],
    'enclosing_symbol' => 'Illuminate\\Routing\\RoutingServiceProvider::registerUrlGenerator', 'closure_witness' => null, 'relay_sites' => [], 'replaces' => null]);
$containerPath = 'vendor/laravel/framework/src/Illuminate/Container/Container.php';
$buildCalls = $finder->find($tree($containerPath), static fn ($n): bool => $n instanceof PhpParser\Node\Expr\MethodCall && $n->name instanceof PhpParser\Node\Identifier && $n->name->name === 'build' && $n->var instanceof PhpParser\Node\Expr\Variable && $n->var->name === 'this' && ($n->args[0]->value ?? null) instanceof PhpParser\Node\Expr\Variable && $n->args[0]->value->name === 'concrete');
$call = $buildCalls[0];
$bridges = ['resolve_build' => ['entry' => ['path' => 'app/Runtime/RuntimeApplication.php', 'sha256' => $hash('app/Runtime/RuntimeApplication.php'), 'symbol' => 'App\\Runtime\\RuntimeApplication::build', 'byte_span' => [0, filesize($base.'/app/Runtime/RuntimeApplication.php')]],
    'callee' => ['path' => $containerPath, 'sha256' => $hash($containerPath), 'symbol' => 'Illuminate\\Container\\Container::resolve', 'byte_span' => [$call->getStartFilePos(), $call->getEndFilePos()+1]], 'static_site_id' => 'test.fixture.build', 'guard_descriptors' => []]];
$testPath = 'tests/Unit/Runtime/ContextualAdmissionTest.php';
$contextCall = $finder->findFirst($tree($testPath), static fn ($n): bool => $n instanceof PhpParser\Node\Expr\MethodCall && $n->name instanceof PhpParser\Node\Identifier && $n->name->name === 'registerContextual');
$registrations['context.test'] = ['path' => $testPath, 'sha256' => $hash($testPath), 'call_span' => [$contextCall->getStartFilePos(), $contextCall->getEndFilePos()+1],
    'enclosing_symbol' => 'RuntimeAdmissionTests\\FixtureProvider::register', 'api' => 'registerContextual', 'receiver' => '$this->app', 'record_id' => 'di.context.notifications.value',
    'abstract' => null, 'concrete_kind' => null, 'concrete' => null, 'closure_witness' => null, 'relay_sites' => []];
$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->isFile() && $file->getExtension() === 'php') { $path = substr($file->getPathname(), strlen($base)+1); $files[$path] = hash_file('sha256', $file->getPathname()); }
}
$attributes = [];
foreach ([RuntimeAdmissionTests\UnknownAttributeTarget::class, RuntimeAdmissionTests\BindTarget::class, RuntimeAdmissionTests\MetadataTarget::class, RuntimeAdmissionTests\WrongMetadataScopeTarget::class, RuntimeAdmissionTests\MetadataLookalikeTarget::class] as $class) {
    $reflection = new ReflectionClass($class); $objects = [[$reflection, $class, 'class', null]];
    if ($ctor = $reflection->getConstructor()) {
        foreach ($ctor->getParameters() as $param) { $objects[] = [$param, $class.'::__construct', 'parameter', $param->getName()]; }
    }
    foreach ($objects as [$object,$symbol,$scope,$parameter]) {
        foreach ($object->getAttributes() as $ordinal => $attr) { $attributes[] = ['path' => $testPath, 'sha256' => $hash($testPath), 'symbol' => $symbol, 'scope' => $scope, 'parameter' => $parameter, 'ordinal' => $ordinal, 'identity' => $attr->getName(), 'attribute_span' => [0, 1]]; }
    }
}
$members = [];
$valuesClass = $finder->findFirst($tree($testPath), static fn ($n): bool => $n instanceof PhpParser\Node\Stmt\Class_ && $n->name?->name === 'FixtureValues');
foreach ($valuesClass->getMethods() as $method) {
    foreach ($finder->findInstanceOf($method->stmts, PhpParser\Node\Expr\MethodCall::class) as $node) {
        if ($node->name instanceof PhpParser\Node\Identifier && $node->name->name === 'instance') {
            $members[] = ['path' => $testPath, 'sha256' => $hash($testPath), 'call_span' => [$node->getStartFilePos(), $node->getEndFilePos()+1],
                'enclosing_symbol' => 'RuntimeAdmissionTests\\FixtureValues::'.$method->name->name, 'dispatch' => 'instance_di', 'static_class' => null, 'member' => 'instance', 'site_ids' => []];
        }
    }
}
$audit = ['schema_version' => 1, 'files' => $files, 'members' => $members, 'registrations' => $registrations, 'attributes' => $attributes, 'guard_bridges' => $bridges];
file_put_contents($base.'/runtime/di-admission.json', json_encode($audit, JSON_THROW_ON_ERROR));
file_put_contents($base.'/architecture/composition/runtime-di-bindings.json', json_encode(['schema_version' => 1, 'recipes' => $recipes], JSON_THROW_ON_ERROR));
$files['runtime/di-admission.json'] = $hash('runtime/di-admission.json');
$files['architecture/composition/runtime-di-bindings.json'] = $hash('architecture/composition/runtime-di-bindings.json');
$records = [];
foreach (['Events\\EventServiceProvider', 'Log\\LogServiceProvider', 'Log\\Context\\ContextServiceProvider', 'Routing\\RoutingServiceProvider'] as $short) {
    $id = 'framework.provider.'.$short;
    $id = str_replace('\\', '.', $id);
    $records[$id] = ['id' => $id, 'kind' => 'provider', 'target' => 'Illuminate\\'.$short, 'processes' => ['http'], 'disposition' => 'active', 'capability' => null];
}
$records['provider.test'] = ['id' => 'provider.test', 'kind' => 'provider', 'target' => RuntimeAdmissionTests\FixtureProvider::class, 'processes' => ['http'], 'disposition' => 'active', 'capability' => null];
$descriptor = ['path' => $testPath, 'sha256' => $hash($testPath), 'symbol' => 'test.fixture', 'start_line' => 1, 'end_line' => 200];
$records['di.context.notifications.value'] = ['id' => 'di.context.notifications.value', 'a1_ids' => [], 'kind' => 'di_context', 'processes' => ['http'],
    'provider' => 'provider.test', 'target' => RuntimeAdmissionTests\DefaultTarget::class, 'source' => ['path' => $testPath, 'sha256' => $hash($testPath)],
    'disposition' => 'pending_capability', 'capability' => 'notifications.value.factory', 'depends_on' => [], 'parameter' => 'value', 'selector' => 'parameter_name', 'lifetime' => 'invocation',
    'factory' => ['class' => Factory::class, 'method' => 'value', 'source' => $descriptor], 'target_source' => $descriptor, 'registration_source' => $descriptor];
$providerIds = array_keys(array_filter($records, static fn ($r) => $r['kind'] === 'provider')); sort($providerIds);
$recordIds = array_keys($records); sort($recordIds); $recipeIds = array_column($recipes, 'id'); sort($recipeIds);
$policy = ['schema_version' => 1, 'runtime' => 'notifications', 'process' => 'http', 'providers' => $providerIds, 'records' => $recordIds, 'recipes' => $recipeIds];
$process = ['records' => array_keys($records), 'providers' => array_column(array_filter($records, static fn ($r) => $r['kind'] === 'provider'), 'target'),
    'di_admission' => ['schema_version' => 1, 'audit' => ['path' => 'runtime/di-admission.json', 'sha256' => $files['runtime/di-admission.json']],
        'recipes_sha256' => $files['architecture/composition/runtime-di-bindings.json'], 'policy_sha256' => hash('sha256', edufy_runtime_canonical($policy))]];
$receipt = ['base_path' => $base, 'runtime' => 'notifications', 'process' => 'http', 'revision' => str_repeat('a',40), 'composition_sha256' => str_repeat('b',64), 'artifact_sha256' => str_repeat('c',64),
    'context' => 'test', 'storage_root' => $base.'/storage', 'cache_root' => $base.'/storage/cache', 'artifact' => ['files' => $files],
    'composition' => ['records' => $records, 'capabilities' => ['notifications.value.factory' => ['available' => false, 'owner' => 'notifications', 'reason' => 'test.unavailable']],
        'profiles' => ['notifications' => ['modules' => [], 'processes' => ['http' => $process]]]]];
file_put_contents($base.'/receipt.json', json_encode($receipt, JSON_THROW_ON_ERROR));
} else { $loader->addClassMap(require $base.'/vendor/composer/autoload_classmap.php'); $receipt = json_decode(file_get_contents($base.'/receipt.json'), true, flags: JSON_THROW_ON_ERROR); }
$cases = [];
$check = static function (bool $ok, string $id) use (&$cases): void { if (! $ok) { throw new LogicException('FAIL '.$id); } $cases[$id] = 'PASS'; };
$denied = static function (string $id, callable $call) use ($check): void {
    try { $call(); throw new LogicException('Missing denial '.$id); }
    catch (App\Runtime\CapabilityUnavailable $e) { $check(in_array($e->operation, ['runtime.di.contextual.registration','notifications.value.factory'], true), $id); }
};
$fresh = static function (bool $available = false) use ($base, $receipt): RuntimeApplication {
    $copy = $receipt; $copy['composition']['capabilities']['notifications.value.factory']['available'] = $available;
    $app = new RuntimeApplication($base, new RuntimeSelection($copy));
    RuntimeAdmissionTests\FixtureValues::config($app);
    return $app;
};
RuntimeAdmissionTests\bindingCases($fresh, $check, $denied);
RuntimeAdmissionTests\contextualCases($fresh, $check, $denied);
edufy_runtime_di_join($base, $receipt['artifact'], $receipt['composition'], 'notifications', 'http');
$check(true, 'bootstrap.exact_digest_join');
$bad = $receipt['composition']; $bad['profiles']['notifications']['processes']['http']['di_admission']['policy_sha256'] = str_repeat('0',64);
try { edufy_runtime_di_join($base, $receipt['artifact'], $bad, 'notifications','http'); throw new LogicException('Missing role denial.'); }
catch (RuntimeException $e) { $check($e->getMessage() === 'DI role policy digest mismatch.', 'bootstrap.role_mismatch'); }
echo json_encode(['php' => PHP_VERSION, 'case_count' => count($cases), 'cases' => $cases, 'fixture_only' => true, 'actual_runtime_source_sha256' => $hash('app/Runtime/RuntimeApplication.php'), 'db' => false, 'network' => false], JSON_THROW_ON_ERROR).PHP_EOL;

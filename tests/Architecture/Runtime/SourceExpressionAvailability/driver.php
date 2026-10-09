<?php

declare(strict_types=1);
use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

// Three modes remain separate: pure AST extraction, actual isolated runtime, consumer integration held.
$root = dirname(__DIR__, 4);
$base = $argv[2] ?? throw new RuntimeException('Fixture path required.');
$mode = $argv[1] ?? '';
if (in_array($mode, ['--extract', '--extract-uncached', '--extract-records'], true)) {
    spl_autoload_register(static function (string $class) use ($root): void {
        if (str_starts_with($class, 'PhpParser\\')) {
            require $root.'/vendor/nikic/php-parser/lib/'.str_replace('\\', '/', $class).'.php';
        }
    });
    require $root.'/scripts/hybrid/source-symbols.php';
    require $root.'/scripts/hybrid/source-di.php';
    function canonical(mixed $value): string
    {
        $normalize = static function (mixed $value) use (&$normalize): mixed {
            if (is_object($value) || is_array($value) && ! array_is_list($value)) {
                $value = (array) $value;
                ksort($value);

                return (object) array_map($normalize, $value);
            }

            return is_array($value) ? array_map($normalize, $value) : $value;
        };

        return json_encode($normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    $hash = static fn (string $path): string => hash_file('sha256', $base.'/'.$path);
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $trees = [];
    $methods = [];
    $registrations = [];
    $attributes = [];
    $members = [];
    $files = [];
    $recordMode = $mode === '--extract-records';
    $rawOrigins = [];
    $propertyMaps = [];
    $extraProviders = $recordMode ? ['Filesystem\\FilesystemServiceProvider', 'Cache\\CacheServiceProvider', 'Foundation\\Providers\\FormRequestServiceProvider',
        'Foundation\\Support\\Providers\\EventServiceProvider', 'Foundation\\Support\\Providers\\RouteServiceProvider'] : [];
    $paths = ['app/Runtime/RuntimeApplication.php', 'app/Runtime/CallbackAdmission.php', 'app/Runtime/BindingAdmission.php',
        'app/Runtime/SourceDIAdmission.php', 'app/Runtime/LoadRuntimeConfiguration.php',
        'tests/Unit/Runtime/SourceExpressionAdmissionTest.php',
        'vendor/laravel/framework/src/Illuminate/Container/Container.php', 'vendor/laravel/framework/src/Illuminate/Foundation/Application.php',
        'vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/LoadConfiguration.php',
        'vendor/laravel/framework/src/Illuminate/Foundation/EnvironmentDetector.php',
        'vendor/laravel/framework/src/Illuminate/Events/EventServiceProvider.php',
        'vendor/laravel/framework/src/Illuminate/Log/LogServiceProvider.php',
        'vendor/laravel/framework/src/Illuminate/Log/Context/ContextServiceProvider.php',
        'vendor/laravel/framework/src/Illuminate/Routing/RoutingServiceProvider.php'];
    foreach ($extraProviders as $provider) {
        $paths[] = 'vendor/laravel/framework/src/Illuminate/'.str_replace('\\', '/', $provider).'.php';
    }
    foreach ($paths as $path) {
        $traverser = new NodeTraverser;
        $traverser->addVisitor(new NameResolver);
        $nodes = $traverser->traverse($parser->parse(file_get_contents($base.'/'.$path)));
        $visitor = new SourceDI($path, $hash($path), file_get_contents($base.'/'.$path));
        $traverser = new NodeTraverser;
        $traverser->addVisitor($visitor);
        $traverser->traverse($nodes);
        $trees[$path] = $nodes;
        $methods += $visitor->methods;
        $registrations += $visitor->registrations;
        $attributes = [...$attributes, ...$visitor->attributes];
        $members += $visitor->joinedMembers([]);
        $rawOrigins = [...$rawOrigins, ...$visitor->origins];
        $propertyMaps += $visitor->propertyMaps;
    }
    $methodNode = static function (string $symbol) use ($trees, $methods, $finder): ClassMethod {
        return $finder->findFirst($trees[$methods[$symbol]['descriptor']['path']], static fn ($node): bool => $node instanceof ClassMethod
            && $node->getStartFilePos() === $methods[$symbol]['descriptor']['byte_span'][0]);
    };
    $descriptor = static function (string $symbol, Node $node) use ($methods): array {
        return array_replace($methods[$symbol]['descriptor'], ['byte_span' => [$node->getStartFilePos(), $node->getEndFilePos() + 1]]);
    };
    $callNode = static function (string $symbol, string $api, ?string $selector = null) use ($methodNode, $finder): MethodCall {
        $hits = $finder->find($methodNode($symbol)->stmts, static function ($node) use ($api, $selector): bool {
            if (! $node instanceof MethodCall || ! $node->name instanceof Identifier || $node->name->name !== $api) {
                return false;
            }

            return $selector === null || ($node->args[0]->value instanceof String_ && $node->args[0]->value->value === $selector);
        });
        if (count($hits) !== 1) {
            throw new LogicException('Ambiguous mechanism call '.$symbol.' '.$api.' '.($selector ?? ''));
        }

        return $hits[0];
    };
    $closureWitness = static function (Node $node, string $symbol): array {
        $parameters = array_map(static fn ($p, $i): array => ['name' => $p->var->name, 'ordinal' => $i,
            'type' => SourceDI::fingerprint($p->type), 'default' => SourceDI::fingerprint($p->default),
            'variadic' => $p->variadic, 'by_reference' => $p->byRef, 'attributes' => SourceDI::fingerprint($p->attrGroups)], $node->params, array_keys($node->params));
        $captures = [];
        if ($node instanceof Closure) {
            foreach ($node->uses as $use) {
                $captures[] = ['name' => $use->var->name, 'by_reference' => $use->byRef];
            }
        } else {
            foreach ((new NodeFinder)->findInstanceOf($node->expr, Variable::class) as $var) {
                if (is_string($var->name) && $var->name !== 'this' && ! in_array($var->name, array_column($parameters, 'name'), true)) {
                    $captures[$var->name] = ['name' => $var->name, 'by_reference' => false];
                }
            }
            ksort($captures);
            $captures = array_values($captures);
        }

        return ['byte_span' => [$node->getStartFilePos(), $node->getEndFilePos() + 1], 'start_line' => $node->getStartLine(),
            'end_line' => $node->getEndLine(), 'ast_sha256' => hash('sha256', canonical(SourceDI::fingerprint($node))),
            'parameters' => $parameters, 'captures' => $captures, 'enclosing_symbol' => $symbol];
    };
    $original = json_decode(file_get_contents($root.'/architecture/composition/runtime-di-bindings.json'), true, flags: JSON_THROW_ON_ERROR);
    $recipes = [];
    foreach ($original['recipes'] as $recipe) {
        $hits = array_values(array_filter($registrations, static fn (array $row): bool => $row['api'] === $recipe['api']
            && $row['abstract'] === $recipe['abstract'] && $row['enclosing_symbol'] === $recipe['enclosing_symbol']));
        if (count($hits) !== 1) {
            throw new LogicException('Recipe ambiguous '.$recipe['id']);
        }
        $row = $hits[0];
        $recipe['source']['sha256'] = $row['sha256'];
        $recipe['call_span'] = $row['call_span'];
        $recipe['closure_witness'] = $row['closure_witness'];
        foreach ($recipe['relay_sites'] as &$relay) {
            if (str_ends_with($relay['symbol'], '::getClosure')) {
                $relay['sha256'] = $hash($relay['path']);

                continue;
            }
            $symbol = $relay['symbol'];
            $relayApi = str_ends_with($symbol, '::scoped') ? 'singleton' : 'bind';
            $relay = $descriptor($symbol, $callNode($symbol, $relayApi));
        }
        unset($relay);
        $recipes[] = $recipe;
    }
    $bridge = static function (string $entry, string $callee, string $api) use ($descriptor, $callNode, $methods): array {
        $node = $callNode($callee, $api);

        return ['entry' => $methods[$entry]['descriptor'], 'callee' => $descriptor($callee, $node),
            'static_site_id' => hash('sha256', canonical($descriptor($callee, $node))),
            'guard_descriptors' => [$methods['App\\Runtime\\RuntimeApplication::assertDIIntegrity']['descriptor']]];
    };
    $bridges = [$bridge('App\\Runtime\\RuntimeApplication::build', 'Illuminate\\Container\\Container::resolve', 'build')];
    // Actual BoundMethod static call in Container::call.
    $callee = 'Illuminate\\Container\\Container::call';
    $node = $finder->findFirst($methodNode($callee)->stmts, static fn ($node): bool => $node instanceof StaticCall);
    $bridges[] = ['entry' => $methods['App\\Runtime\\RuntimeApplication::call']['descriptor'], 'callee' => $descriptor($callee, $node),
        'static_site_id' => hash('sha256', canonical($descriptor($callee, $node))), 'guard_descriptors' => []];
    $records = [];
    foreach (['Events\\EventServiceProvider', 'Log\\LogServiceProvider', 'Log\\Context\\ContextServiceProvider', 'Routing\\RoutingServiceProvider', 'Support\\AggregateServiceProvider', ...$extraProviders] as $short) {
        $id = 'framework.provider.'.str_replace('\\', '.', $short);
        $providerPath = 'vendor/laravel/framework/src/Illuminate/'.str_replace('\\', '/', $short).'.php';
        $records[$id] = ['id' => $id, 'kind' => 'provider', 'target' => 'Illuminate\\'.$short, 'processes' => ['console'],
            'source' => ['path' => $providerPath, 'sha256' => $hash($providerPath)], 'disposition' => 'active', 'capability' => null, 'registration_mode' => 'base'];
    }
    if ($recordMode) {
        $proposals = json_decode(file_get_contents($root.'/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/resume-record-bindings/extract.stdout'), true, flags: JSON_THROW_ON_ERROR)['proposals'];
        foreach ($proposals as $proposal) {
            $record = $proposal['record'];
            if (! in_array($record['provider'], array_map(static fn ($short) => 'Illuminate\\'.$short, $extraProviders), true)) {
                continue;
            }
            $record['processes'] = ['console'];
            $records[$record['id']] = $record;
            foreach ($registrations as &$registration) {
                if ($registration['path'] === $record['source']['path'] && $registration['enclosing_symbol'] === $record['source']['symbol']
                    && $registration['abstract'] === ($record['abstract'] ?? $record['class'])
                    && $registration['api'] === ($record['kind'] === 'alias' ? 'alias' : $record['lifetime'])) {
                    $registration['record_id'] = $record['id'];
                }
            }
            unset($registration);
        }
    }
    $origins = [];
    $add = static function (string $api, ?string $selector, string $phase, string $symbol, Node $call,
        ?Node $closure, ?string $provider, ?string $recipe, string $storage, string $valueKind = 'literal_closure') use (&$origins, $descriptor, $closureWitness): void {
        $origins[] = ['api' => $api, 'selector' => $selector, 'registration' => $descriptor($symbol, $call),
            'callback' => $closure === null ? null : $descriptor($symbol, $closure),
            'witness' => $closure === null ? null : $closureWitness($closure, $symbol), 'provider_record' => $provider,
            'recipe_id' => $recipe, 'record_id' => null, 'registration_phase' => $phase, 'value_kind' => $valueKind, 'storage' => $storage];
    };
    $symbol = 'App\\Runtime\\RuntimeApplication::__construct';
    foreach (['auth', 'view.engine.resolver'] as $key) {
        $node = $callNode($symbol, 'afterResolving', $key);
        $add('afterResolving', $key, 'runtime_init', $symbol, $node, $node->args[1]->value, null, null, 'afterResolvingCallbacks');
    }
    $node = $callNode($symbol, 'beforeResolving');
    foreach (['queue', 'queue.worker', 'queue.listener', 'queue.connection', 'Illuminate\\Queue\\QueueManager', 'Illuminate\\Queue\\Worker', 'Illuminate\\Queue\\Listener', 'Illuminate\\Queue\\SyncQueue'] as $key) {
        $add('beforeResolving', $key, 'runtime_init', $symbol, $node, $node->args[1]->value, null, null, 'beforeResolvingCallbacks');
    }
    $symbol = 'Illuminate\\Log\\Context\\ContextServiceProvider::register';
    $node = $callNode($symbol, 'resolving');
    $add('resolving', 'Illuminate\\Log\\Context\\Repository', 'register', $symbol, $node, $node->args[1]->value,
        'framework.provider.Log.Context.ContextServiceProvider', 'di.base.recipe.05', 'resolvingCallbacks');
    $symbol = 'Illuminate\\Foundation\\Application::registerDeferredProvider';
    $node = $callNode($symbol, 'booting');
    $add('booting', null, 'deferred_registration', $symbol, $node, $node->args[0]->value,
        'framework.provider.Support.AggregateServiceProvider', null, 'bootingCallbacks');
    $symbol = 'Illuminate\\Routing\\RoutingServiceProvider::registerUrlGenerator';
    $node = $callNode($symbol, 'rebinding', 'request');
    $requestClosure = $finder->findFirst($methodNode('Illuminate\\Routing\\RoutingServiceProvider::requestRebinder')->stmts, static fn ($n): bool => $n instanceof Closure);
    $add('rebinding', 'request', 'active_factory', $symbol, $node, $requestClosure, 'framework.provider.Routing.RoutingServiceProvider', 'di.base.recipe.08', 'reboundCallbacks');
    $node = $callNode($symbol, 'rebinding', 'routes');
    $add('rebinding', 'routes', 'active_extender', $symbol, $node, $node->args[1]->value,
        'framework.provider.Routing.RoutingServiceProvider', null, 'reboundCallbacks');
    $symbol = 'Illuminate\\Foundation\\Bootstrap\\LoadConfiguration::bootstrap';
    $node = $callNode($symbol, 'detectEnvironment');
    $add('detectEnvironment', null, 'configuration_bootstrap', $symbol, $node, $node->args[0]->value,
        null, 'di.base.recipe.17', 'environmentResolver');
    $node = $callNode($symbol, 'resolveEnvironmentUsing');
    $add('resolveEnvironmentUsing', null, 'configuration_bootstrap', $symbol, $node, null,
        null, 'di.base.recipe.17', 'environmentResolver', 'application_bound_method');
    $symbol = 'Illuminate\\Container\\Container::offsetSet';
    $node = $callNode($symbol, 'bind');
    $add('bind', 'env', 'configuration_bootstrap', $symbol, $node, $node->args[1]->value->else,
        null, null, 'environment_value_binding', 'source_value_closure');
    if ($recordMode) {
        foreach ($rawOrigins as $raw) {
            foreach ($extraProviders as $short) {
                $providerClass = 'Illuminate\\'.$short;
                if (! str_starts_with($raw['registration']['symbol'], $providerClass.'::') || $raw['witness'] === null) {
                    continue;
                }
                $phase = str_ends_with($raw['registration']['symbol'], '::boot') ? 'boot' : 'register';
                foreach ($rawOrigins as $outer) {
                    if ($outer['callback'] !== null && $outer['registration']['path'] === $raw['registration']['path']
                        && $outer['callback']['byte_span'][0] <= $raw['registration']['byte_span'][0]
                        && $raw['registration']['byte_span'][1] <= $outer['callback']['byte_span'][1]) {
                        $phase = 'callback';
                        break;
                    }
                }
                $origins[] = $raw + ['provider_record' => 'framework.provider.'.str_replace('\\', '.', $short), 'recipe_id' => null,
                    'record_id' => null, 'registration_phase' => $phase, 'value_kind' => 'literal_closure', 'storage' => $raw['api'].'Callbacks'];
            }
        }
    }
    foreach ($rawOrigins as $raw) {
        if ($raw['registration']['symbol'] === 'Illuminate\\Events\\EventServiceProvider::register'
            && in_array($raw['api'], ['setQueueResolver', 'setTransactionManagerResolver'], true)) {
            $origins[] = $raw + ['provider_record' => 'framework.provider.Events.EventServiceProvider', 'recipe_id' => 'di.base.recipe.03',
                'record_id' => null, 'registration_phase' => 'active_factory', 'value_kind' => 'literal_closure',
                'storage' => $raw['api'] === 'setQueueResolver' ? 'queueResolver' : 'transactionManagerResolver'];
        }
    }
    // These records authenticate actual runtime origins; ordinary outer coverage is a separate gate.
    $relation = static function (string $parent, string $entry, string $mechanism, array $contract, array $origins) use ($members, $methods): array {
        $hits = array_filter($members, static fn (array $row): bool => $row['enclosing_symbol'] === $parent
            && ($row['dispatch'] === 'dynamic_static' || $parent === 'Illuminate\\Container\\Container::offsetSet' && $row['member'] === 'bind'));
        if (count($hits) !== 1) {
            throw new LogicException('Ambiguous relation member '.$parent);
        }
        $id = array_key_first($hits);
        $row = $hits[$id];

        return ['kind' => 'source_expression_relation', 'member_id' => $id, 'parent' => $methods[$parent]['descriptor'],
            'operand' => ['path' => $row['path'], 'sha256' => $row['sha256'], 'symbol' => $row['enclosing_symbol'], 'byte_span' => $row['call_span']],
            'ordinary_site_ids' => $row['site_ids'], 'entry' => $methods[$entry]['descriptor'], 'callee' => $methods[$parent]['descriptor'],
            'guard_descriptors' => [$methods['App\\Runtime\\RuntimeApplication::assertDIIntegrity']['descriptor']],
            'scope' => ['runtime' => 'selected_runtime', 'process' => 'selected_process', 'application_class' => 'App\\Runtime\\RuntimeApplication'],
            'mechanism' => $mechanism, 'contract' => $contract, 'origins' => $origins];
    };
    $bridges[] = $relation('Illuminate\\Container\\Container::rebound', 'App\\Runtime\\RuntimeApplication::installCallback', 'callback_ledger',
        ['tables' => ['beforeResolvingCallbacks', 'resolvingCallbacks', 'afterResolvingCallbacks', 'reboundCallbacks', 'bootingCallbacks']],
        array_values(array_filter($origins, static fn (array $origin): bool => ! in_array($origin['api'], ['bind', 'detectEnvironment', 'resolveEnvironmentUsing'], true))));
    $valueOrigin = array_values(array_filter($origins, static fn ($origin) => $origin['api'] === 'bind'))[0];
    $assignment = $finder->findFirst($methodNode('Illuminate\\Foundation\\Application::detectEnvironment')->stmts, static fn ($n): bool => $n instanceof Assign);
    $bridges[] = $relation('Illuminate\\Container\\Container::offsetSet', 'App\\Runtime\\RuntimeApplication::offsetSet', 'source_value_binding',
        ['abstract' => 'env', 'lifetime' => 'transient', 'assignment' => $descriptor('Illuminate\\Foundation\\Application::detectEnvironment', $assignment),
            'offset_registration' => $valueOrigin['registration'], 'closure_witness' => $valueOrigin['witness'],
            'detector_origin' => $methods['Illuminate\\Foundation\\EnvironmentDetector::detect']['descriptor'], 'build_bridge_id' => $bridges[0]['static_site_id']], [$valueOrigin]);
    $bridges[] = $relation('Illuminate\\Container\\Container::currentEnvironmentIs', 'App\\Runtime\\RuntimeApplication::currentEnvironmentIs', 'environment_setup_invocation',
        ['setup' => $methods['App\\Runtime\\LoadRuntimeConfiguration::bootstrap']['descriptor'],
            'detector' => $methods['Illuminate\\Foundation\\EnvironmentDetector::detect']['descriptor'],
            'method' => $methods['Illuminate\\Foundation\\Application::environment']['descriptor'], 'scalar_binding_origin' => $valueOrigin['registration']],
        array_values(array_filter($origins, static fn (array $origin): bool => in_array($origin['api'], ['detectEnvironment', 'resolveEnvironmentUsing'], true))));
    $classmap = require $base.'/vendor/composer/autoload_classmap.php';
    foreach (glob($base.'/app/Runtime/*.php') as $path) {
        $classmap['App\\Runtime\\'.basename($path, '.php')] = $path;
    }
    foreach (glob($base.'/app/Runtime/Auth/*.php') as $path) {
        $classmap['App\\Runtime\\Auth\\'.basename($path, '.php')] = $path;
    }
    $classmap['RuntimeSourceExpressionTests\\AfterCommitProbe'] = $base.'/tests/Unit/Runtime/SourceExpressionAdmissionTest.php';
    $classmap['RuntimeSourceExpressionTests\\MetadataDefaultTarget'] = $base.'/tests/Unit/Runtime/SourceExpressionAdmissionTest.php';
    file_put_contents($base.'/vendor/composer/autoload_classmap.php', '<?php return '.var_export($classmap, true).';');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php' && ! str_starts_with(substr($file->getPathname(), strlen($base) + 1), 'storage/')) {
            $files[substr($file->getPathname(), strlen($base) + 1)] = hash_file('sha256', $file->getPathname());
        }
    }
    $audit = ['schema_version' => 1, 'files' => $files, 'members' => $members, 'registrations' => $registrations, 'attributes' => $attributes, 'guard_bridges' => $bridges];
    file_put_contents($base.'/runtime/di-admission.json', json_encode($audit, JSON_THROW_ON_ERROR));
    file_put_contents($base.'/architecture/composition/runtime-di-bindings.json', json_encode(['schema_version' => 1, 'recipes' => $recipes], JSON_THROW_ON_ERROR));
    $files['runtime/di-admission.json'] = $hash('runtime/di-admission.json');
    $files['architecture/composition/runtime-di-bindings.json'] = $hash('architecture/composition/runtime-di-bindings.json');
    $providerRecords = array_filter($records, static fn ($record) => $record['kind'] === 'provider');
    $providerIds = array_keys($providerRecords);
    sort($providerIds);
    $recordIds = array_keys($records);
    sort($recordIds);
    $recipeIds = array_column($recipes, 'id');
    sort($recipeIds);
    $policy = ['schema_version' => 1, 'runtime' => 'community', 'process' => 'console', 'providers' => $providerIds, 'records' => $recordIds, 'recipes' => $recipeIds];
    $process = ['records' => array_keys($records), 'providers' => array_column($providerRecords, 'target'), 'config' => [], 'aliases' => [],
        'di_admission' => ['schema_version' => 1, 'audit' => ['path' => 'runtime/di-admission.json', 'sha256' => $files['runtime/di-admission.json']],
            'recipes_sha256' => $files['architecture/composition/runtime-di-bindings.json'], 'policy_sha256' => hash('sha256', canonical($policy))]];
    $receipt = ['base_path' => $base, 'runtime' => 'community', 'process' => 'console', 'context' => 'test',
        'revision' => str_repeat('a', 40), 'composition_sha256' => str_repeat('b', 64), 'artifact_sha256' => str_repeat('c', 64),
        'storage_root' => $base.'/storage', 'cache_root' => $base.'/storage/cache', 'artifact' => ['files' => $files],
        'composition' => ['records' => $records, 'capabilities' => [], 'profiles' => ['community' => ['modules' => [], 'processes' => ['console' => $process]]]]];
    file_put_contents($base.'/receipt.json', json_encode($receipt, JSON_THROW_ON_ERROR));
    $cache = $base.'/storage/cache';
    if (! is_dir($cache)) {
        mkdir($cache, 0700, true);
    }
    $contents = "<?php return ['app'=>['env'=>'mechanism','timezone'=>'UTC','url'=>'http://localhost','providers'=>[],'aliases'=>[]]];";
    $cached = $mode !== '--extract-uncached';
    if ($cached) {
        file_put_contents($cache.'/config.php', $contents);
    } elseif (is_file($cache.'/config.php')) {
        unlink($cache.'/config.php');
    }
    file_put_contents($cache.'/.lock', '');
    $cacheFiles = $cached ? ['config.php' => hash('sha256', $contents)] : [];
    $cacheAbsent = $cached ? ['routes-v7.php', 'events.php', 'services.php', 'packages.php'] : ['config.php', 'routes-v7.php', 'events.php', 'services.php', 'packages.php'];
    if ($recordMode) {
        $packages = "<?php return ['edufy/composition'=>['providers'=>[],'aliases'=>[]]];";
        file_put_contents($cache.'/packages.php', $packages);
        $cacheFiles['packages.php'] = hash('sha256', $packages);
        $cacheAbsent = array_values(array_diff($cacheAbsent, ['packages.php']));
    }
    file_put_contents($cache.'/identity.json', json_encode(['schema_version' => 1, ...array_intersect_key($receipt, array_flip(['runtime', 'process', 'revision', 'composition_sha256', 'artifact_sha256'])),
        'generation' => str_repeat('d', 24), 'files' => $cacheFiles ?: new stdClass,
        'absent' => $cacheAbsent, 'sealed' => true], JSON_THROW_ON_ERROR));
    echo json_encode(['mode' => 'pure_ast_mechanism_extraction', 'recipes' => count($recipes), 'origins' => count($origins), 'files' => count($files),
        'product_autoload' => false, 'source_consumer_acceptance' => false], JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}
if ($mode === '--consumers') {
    throw new RuntimeException('Consumer integration requires the separately reviewed final canonical source projection.');
}
if (! in_array($mode, ['--runtime', '--runtime-nonconsole', '--runtime-uncached', '--runtime-records'], true)) {
    throw new RuntimeException('Unknown mode.');
}
$console = $mode !== '--runtime-nonconsole';
if (! $console) {
    putenv('APP_RUNNING_IN_CONSOLE=false');
}
$loader = require $base.'/vendor/autoload.php';
$loader->addClassMap(require $base.'/vendor/composer/autoload_classmap.php');
require $base.'/bootstrap/runtime.php';
require $base.'/tests/Unit/Runtime/SourceExpressionAdmissionTest.php';
$receipt = json_decode(file_get_contents($base.'/receipt.json'), true, flags: JSON_THROW_ON_ERROR);
RuntimeSourceExpressionTests\run($receipt, $console, $mode !== '--runtime-uncached');

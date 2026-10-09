<?php

declare(strict_types=1);

namespace App\Runtime;

/** Immutable source authority. Its inputs are release-verifier outputs, never traces. */
final readonly class SourceDIAdmission
{
    private array $audit;
    private array $recipes;
    private array $policy;
    private array $classmap;

    public function __construct(private RuntimeSelection $selection, private RegistrationScope $scope, private CompositionTrace $trace)
    {
        $receipt = $selection->receipt;
        $di = $selection->composition()['di_admission'] ?? null;
        if (! is_array($di) || ($di['schema_version'] ?? null) !== 1 || ($di['audit']['path'] ?? null) !== 'runtime/di-admission.json') {
            throw new \RuntimeException('Selected DI admission is required before application construction.');
        }
        $this->audit = $this->read($di['audit']);
        $keys = array_keys($this->audit); sort($keys);
        $expected = ['schema_version', 'files', 'members', 'registrations', 'attributes', 'guard_bridges']; sort($expected);
        if ($keys !== $expected) { throw new \RuntimeException('Invalid DI audit envelope.'); }
        $recipeSource = ['path' => 'architecture/composition/runtime-di-bindings.json', 'sha256' => $di['recipes_sha256']];
        $this->recipes = $this->read($recipeSource);
        if (($this->audit['schema_version'] ?? null) !== 1 || ($this->recipes['schema_version'] ?? null) !== 1) {
            throw new \RuntimeException('DI recipe/audit identity mismatch.');
        }
        $providers = [];
        $records = $selection->composition()['records'];
        foreach ($records as $id) {
            $record = $receipt['composition']['records'][$id];
            if ($record['kind'] === 'provider' && in_array($record['target'], $selection->composition()['providers'], true)) {
                $providers[] = $id;
            }
        }
        $recipeIds = [];
        foreach ($this->recipes['recipes'] as $recipe) {
            if (in_array($selection->process(), $recipe['roles'], true)
                && (in_array($recipe['provider'], $providers, true)
                    || in_array($recipe['provider'], [\Illuminate\Foundation\Application::class, RuntimeApplication::class], true))) {
                $recipeIds[] = $recipe['id'];
            }
        }
        sort($providers, SORT_STRING); sort($records, SORT_STRING); sort($recipeIds, SORT_STRING);
        $this->policy = ['schema_version' => 1, 'runtime' => $selection->runtime(), 'process' => $selection->process(),
            'providers' => $providers, 'records' => $records, 'recipes' => $recipeIds];
        if (! hash_equals($di['policy_sha256'], hash('sha256', edufy_runtime_canonical($this->policy)))) {
            throw new \RuntimeException('DI selected role policy mismatch.');
        }
        foreach ($this->audit['files'] as $path => $hash) {
            $this->verifySource(['path' => $path, 'sha256' => $hash]);
        }
        $classmapPath = 'vendor/composer/autoload_classmap.php';
        $this->verifySource(['path' => $classmapPath, 'sha256' => $receipt['artifact']['files'][$classmapPath] ?? ''], false);
        $this->classmap = require edufy_runtime_path($receipt['base_path'], $classmapPath);
        foreach ($this->audit['guard_bridges'] as $bridge) {
            $this->relation($bridge);
            foreach (array_merge([$bridge['entry'], $bridge['callee']], $bridge['guard_descriptors']) as $descriptor) {
                $this->verifySource(['path' => $descriptor['path'], 'sha256' => $descriptor['sha256']]);
            }
        }
        $ids = [];
        foreach ($this->recipes['recipes'] as $recipe) {
            if (isset($ids[$recipe['id']])) {
                throw new \RuntimeException('Duplicate DI recipe.');
            }
            $ids[$recipe['id']] = true;
            $this->verifySource($recipe['source']);
        }
        foreach ($this->policy['recipes'] as $id) {
            if (! isset($ids[$id])) {
                throw new \RuntimeException('Unknown selected DI recipe.');
            }
        }
    }

    private function read(array $descriptor): array
    {
        $this->verifySource($descriptor, false);
        return edufy_runtime_json(edufy_runtime_path($this->selection->receipt['base_path'], $descriptor['path']));
    }

    public function verifySource(array $source, bool $indexed = true): void
    {
        $path = edufy_runtime_path($this->selection->receipt['base_path'], $source['path']);
        if (($this->selection->receipt['artifact']['files'][$source['path']] ?? null) !== $source['sha256']
            || ($indexed && ($this->audit['files'][$source['path']] ?? null) !== $source['sha256'])
            || ! is_file($path) || ! hash_equals($source['sha256'], hash_file('sha256', $path))) {
            throw new \RuntimeException('DI source identity mismatch: '.$source['path']);
        }
    }

    public function recipes(): array
    {
        return array_values(array_filter($this->recipes['recipes'], fn (array $recipe): bool => in_array($recipe['id'], $this->policy['recipes'], true)));
    }

    public function selectedRecords(string $kind): array
    {
        return array_filter($this->selection->receipt['composition']['records'], fn (array $record): bool => $record['kind'] === $kind
            && in_array($record['id'], $this->policy['records'], true)
            && in_array($this->selection->process(), $record['processes'], true)
            && in_array($record['disposition'], ['active', 'pending_capability', 'replaced'], true));
    }

    public function bindingRegistrations(): array { return $this->audit['registrations']; }

    /** Source descriptors are evidence only; callers must also hold a private runtime origin. */
    public function origin(string $api, ?string $selector, string $phase, array $caller,
        ?\Closure $closure, string $symbol): array
    {
        $matches = [];
        foreach ($this->audit['guard_bridges'] as $relation) {
            if (($relation['kind'] ?? null) !== 'source_expression_relation') { continue; }
            $mechanism = match ($api) {
                'bind' => 'source_value_binding',
                'detectEnvironment', 'resolveEnvironmentUsing' => 'environment_setup_invocation',
                default => 'callback_ledger',
            };
            if ($relation['mechanism'] !== $mechanism) { continue; }
            foreach ($relation['origins'] as $origin) {
                if ($origin['provider_record'] !== null) {
                    $target = $this->selection->receipt['composition']['records'][$origin['provider_record']]['target'];
                    $provider = $this->scope->current();
                    if ($phase === 'deferred_registration' && $closure !== null) {
                        $instance = (new \ReflectionFunction($closure))->getStaticVariables()['instance'] ?? null;
                        $provider = is_object($instance) ? $instance::class : null;
                    } elseif (in_array($phase, ['active_factory', 'active_extender'], true) && $closure !== null) {
                        $receiver = (new \ReflectionFunction($closure))->getClosureThis();
                        $provider = $receiver === null ? null : $receiver::class;
                    }
                    if ($target !== $provider) { continue; }
                }
                if ($origin['api'] === $api && $origin['selector'] === $selector
                    && $origin['registration_phase'] === $phase && $origin['registration']['symbol'] === $symbol) {
                    $matches[edufy_runtime_canonical($origin)] = $origin;
                }
            }
        }
        if (count($matches) !== 1) { $this->deny('source_origin_not_unique'); }
        $origin = array_values($matches)[0];
        $this->witness($origin['registration'], $origin['registration']['byte_span'], $caller);
        if ($closure !== null) { $this->closureWitness($closure, $origin['callback'], $origin['witness']); }
        elseif ($origin['witness'] !== null) { $this->deny('source_origin_callback_missing'); }
        return $origin;
    }

    public function actualCallbackOrigin(string $api, ?string $selector, \Closure $closure, ?object $provider, ?array $caller = null): array
    {
        $matches = [];
        foreach ($this->audit['guard_bridges'] as $relation) {
            if (($relation['kind'] ?? null) !== 'source_expression_relation' || ($relation['mechanism'] ?? null) !== 'callback_ledger') { continue; }
            foreach ($relation['origins'] as $origin) {
                if ($origin['api'] !== $api || $origin['selector'] !== $selector || $origin['callback'] === null || $origin['witness'] === null) { continue; }
                if ($origin['provider_record'] !== null) {
                    $record = $this->selection->receipt['composition']['records'][$origin['provider_record']];
                    if ($provider === null || $record['target'] !== $provider::class) { continue; }
                } elseif (! $provider instanceof \Illuminate\Foundation\Configuration\ApplicationBuilder) { continue; }
                $reflection = new \ReflectionFunction($closure);
                if ($reflection->getFileName() !== $this->selection->receipt['base_path'].'/'.$origin['callback']['path']
                    || $reflection->getStartLine() !== $origin['witness']['start_line'] || $reflection->getEndLine() !== $origin['witness']['end_line']) { continue; }
                if ($caller !== null) {
                    if (($caller['file'] ?? null) !== $reflection->getFileName()) { continue; }
                    $bytes = file_get_contents($reflection->getFileName());
                    $span = $origin['registration']['byte_span'];
                    $start = substr_count(substr($bytes, 0, $span[0]), "\n") + 1;
                    $end = substr_count(substr($bytes, 0, $span[1]), "\n") + 1;
                    if (($caller['line'] ?? 0) < $start || ($caller['line'] ?? 0) > $end) { continue; }
                    $this->witness($origin['registration'], $span, $caller);
                }
                $this->closureWitness($closure, $origin['callback'], $origin['witness']);
                $matches[edufy_runtime_canonical($origin)] = $origin;
            }
        }
        if (count($matches) !== 1) { $this->deny('selected_actual_callback_origin_not_unique'); }
        return array_values($matches)[0];
    }

    public function sameClosureSite(\Closure $left, \Closure $right): bool
    {
        $a = new \ReflectionFunction($left); $b = new \ReflectionFunction($right);
        return $a->getFileName() === $b->getFileName() && $a->getStartLine() === $b->getStartLine()
            && $a->getEndLine() === $b->getEndLine();
    }

    public function closureWitness(\Closure $closure, ?array $descriptor, ?array $witness): void
    {
        if ($descriptor === null || $witness === null) { $this->deny('closure_origin_missing'); }
        $this->verifySource($descriptor);
        $reflection = new \ReflectionFunction($closure);
        $parameters = array_map(static fn (\ReflectionParameter $p): array => ['name' => $p->getName(),
            'ordinal' => $p->getPosition(), 'variadic' => $p->isVariadic(), 'by_reference' => $p->isPassedByReference()], $reflection->getParameters());
        $expected = array_map(static fn (array $p): array => array_intersect_key($p,
            array_flip(['name', 'ordinal', 'variadic', 'by_reference'])), $witness['parameters']);
        $captures = array_keys($reflection->getStaticVariables()); $names = array_column($witness['captures'], 'name');
        sort($captures); sort($names);
        if ($this->relative($reflection->getFileName()) !== $descriptor['path']
            || $reflection->getStartLine() !== $witness['start_line'] || $reflection->getEndLine() !== $witness['end_line']
            || $parameters !== $expected || $captures !== $names) { $this->deny('closure_origin_identity_mismatch'); }
    }

    public function isSourceCall(string $symbol, string $literal, array $caller): bool
    {
        [$class, $method] = explode('::', $symbol, 2);
        $this->classEntry($class); $reflection = new \ReflectionMethod($class, $method);
        if (($caller['file'] ?? null) !== $reflection->getFileName()) { return false; }
        $lines = explode("\n", file_get_contents($reflection->getFileName()));
        $body = implode("\n", array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
        return substr_count($body, $literal) === 1 && ($caller['line'] ?? null) === $reflection->getStartLine()
            + substr_count(substr($body, 0, strpos($body, $literal)), "\n");
    }

    public function sourceCall(string $symbol, string $literal, array $caller): void
    {
        [$class, $method] = explode('::', $symbol, 2);
        $this->classEntry($class);
        $reflection = new \ReflectionMethod($class, $method);
        $path = $this->relative($reflection->getFileName());
        $bytes = file_get_contents(edufy_runtime_path($this->selection->receipt['base_path'], $path));
        $lines = explode("\n", $bytes);
        $body = implode("\n", array_slice($lines, $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1));
        if (substr_count($body, $literal) !== 1 || $this->relative($caller['file'] ?? '') !== $path) {
            $this->deny('finite_source_call_mismatch');
        }
        $line = $reflection->getStartLine() + substr_count(substr($body, 0, strpos($body, $literal)), "\n");
        if (($caller['line'] ?? null) !== $line) { $this->deny('finite_source_call_span_mismatch'); }
    }

    public function warmHelper(): void
    {
        $path = 'vendor/laravel/framework/src/Illuminate/Foundation/helpers.php';
        $this->verifySource(['path' => $path, 'sha256' => $this->audit['files'][$path] ?? '']);
        $reflection = new \ReflectionFunction('app');
        if ($this->relative($reflection->getFileName()) !== $path) { $this->deny('app_helper_declaration_mismatch'); }
        $composer = 'vendor/composer/autoload_files.php';
        $this->verifySource(['path' => $composer, 'sha256' => $this->audit['files'][$composer] ?? '']);
        $files = require edufy_runtime_path($this->selection->receipt['base_path'], $composer);
        $matches = array_keys($files, edufy_runtime_path($this->selection->receipt['base_path'], $path), true);
        if (count($matches) !== 1 || ($GLOBALS['__composer_autoload_files'][$matches[0]] ?? null) !== true) {
            $this->deny('app_helper_composer_load_mismatch');
        }
    }

    private function relation(array $relation): void
    {
        $keys = array_keys($relation); sort($keys);
        if (! isset($relation['kind'])) {
            $expected = ['entry', 'callee', 'static_site_id', 'guard_descriptors']; sort($expected);
            if ($keys !== $expected || ! in_array($relation['callee']['symbol'] ?? null,
                ['Illuminate\\Container\\Container::resolve', 'Illuminate\\Container\\Container::call'], true)) {
                throw new \RuntimeException('Invalid retained DI bridge.');
            }
            $entry = $relation['callee']['symbol'] === 'Illuminate\\Container\\Container::resolve'
                ? RuntimeApplication::class.'::build' : RuntimeApplication::class.'::call';
            if ($relation['entry']['symbol'] !== $entry) { throw new \RuntimeException('Retained DI bridge entry mismatch.'); }
            foreach ([$relation['entry'], $relation['callee'], ...$relation['guard_descriptors']] as $descriptor) { $this->descriptor($descriptor); }
            return;
        }
        $expected = ['kind', 'member_id', 'parent', 'operand', 'ordinary_site_ids', 'entry', 'callee',
            'guard_descriptors', 'scope', 'mechanism', 'contract', 'origins']; sort($expected);
        $contracts = ['binding_factory' => ['recipe_ids', 'bridge_id', 'source_value_origins', 'source_record_ids'],
            'context_factory' => ['record_ids'], 'callback_ledger' => ['tables'],
            'provider_boot' => ['provider_record_ids', 'method'], 'scope_writer' => ['writer_callsites'],
            'callable_conversion' => ['parent_bridge_id', 'conversion'],
            'late_static_value' => ['declaring_class', 'member', 'access'], 'blocked_parent' => ['override', 'reason'],
            'unavailable' => ['reason'], 'source_value_binding' => ['abstract', 'lifetime', 'assignment',
                'offset_registration', 'closure_witness', 'detector_origin', 'build_bridge_id'],
            'environment_setup_invocation' => ['setup', 'detector', 'method', 'scalar_binding_origin'],
            'global_warm_helper' => ['helper', 'getter', 'global_declaration', 'setter_origin', 'guarded_callers']];
        $contract = array_keys($relation['contract'] ?? []); sort($contract);
        $required = $contracts[$relation['mechanism'] ?? ''] ?? []; sort($required);
        if ($keys !== $expected || $required === [] || $contract !== $required
            || $relation['kind'] !== 'source_expression_relation'
            || $relation['scope'] != ['runtime' => 'selected_runtime', 'process' => 'selected_process',
                'application_class' => RuntimeApplication::class]) { throw new \RuntimeException('Invalid source expression relation.'); }
        $member = $this->audit['members'][$relation['member_id']] ?? null;
        if (! is_array($member) || $member['path'] !== $relation['operand']['path']
            || $member['sha256'] !== $relation['operand']['sha256'] || $member['call_span'] !== $relation['operand']['byte_span']
            || $member['site_ids'] !== $relation['ordinary_site_ids'] || $relation['parent']['path'] !== $member['path']
            || $relation['parent']['byte_span'][0] > $member['call_span'][0]
            || $relation['parent']['byte_span'][1] < $member['call_span'][1]) {
            throw new \RuntimeException('Source expression member join mismatch.');
        }
        foreach ([$relation['parent'], $relation['operand'], $relation['entry'], $relation['callee'],
            ...$relation['guard_descriptors']] as $descriptor) { $this->descriptor($descriptor); }
        $values = $relation['contract'];
        $valid = match ($relation['mechanism']) {
            'binding_factory' => array_diff($values['recipe_ids'], $this->policy['recipes']) === []
                && array_diff($values['source_record_ids'], array_column($this->selectedRecords('binding'), 'id')) === [],
            'context_factory' => array_diff($values['record_ids'], $this->policy['records']) === [],
            'provider_boot' => $values['method'] === 'boot' && array_diff($values['provider_record_ids'], $this->policy['providers']) === [],
            'callback_ledger' => array_diff($values['tables'], ['extenders', 'reboundCallbacks', 'beforeResolvingCallbacks',
                'resolvingCallbacks', 'afterResolvingCallbacks', 'registeredCallbacks', 'bootingCallbacks', 'bootedCallbacks', 'queueResolver', 'transactionManagerResolver']) === [],
            'callable_conversion' => $values['conversion'] === 'first_class_callable',
            'late_static_value' => in_array($values['member'], ['VERSION', 'instance', 'setInstance'], true)
                && in_array($values['access'], ['read', 'write', 'method_call'], true),
            'source_value_binding' => $values['abstract'] === 'env' && $values['lifetime'] === 'transient',
            'blocked_parent' => in_array($values['reason'], ['attribute_resolver_denied', 'attribute_after_noninvoking',
                'conditional_attribute_noninvoking', 'selfbuilding_denied', 'resolved_extender_denied', 'configure_noninvoking',
                'method_binding_noninvoking', 'cold_global_noninvoking', 'static_configuration_noninvoking'], true),
            'unavailable' => in_array($values['reason'], ['configure_builder_unproven', 'configure_late_class_unproven',
                'environment_origin_absent', 'method_binding_origin_absent', 'cold_global_singleton_unproven',
                'unknown_callback_origin', 'unknown_selected_route'], true),
            'scope_writer', 'environment_setup_invocation', 'global_warm_helper' => true,
        };
        if (! $valid) { throw new \RuntimeException('Source expression selected contract mismatch.'); }
        $this->contractSources($values);
        foreach ($relation['origins'] as $origin) {
            $originKeys = array_keys($origin); sort($originKeys);
            $expectedOrigin = ['api', 'selector', 'registration', 'callback', 'witness', 'provider_record',
                'recipe_id', 'record_id', 'registration_phase', 'value_kind', 'storage']; sort($expectedOrigin);
            if ($originKeys !== $expectedOrigin
                || ($origin['recipe_id'] !== null && ! in_array($origin['recipe_id'], $this->policy['recipes'], true))
                || ($origin['provider_record'] !== null && ! in_array($origin['provider_record'], $this->policy['providers'], true))
                || ($origin['record_id'] !== null && ! in_array($origin['record_id'], $this->policy['records'], true))) {
                throw new \RuntimeException('Invalid selected source origin.');
            }
            $this->descriptor($origin['registration']);
            if ($origin['callback'] !== null) { $this->descriptor($origin['callback']); }
        }
    }

    private function descriptor(array $descriptor): void
    {
        $keys = array_keys($descriptor); sort($keys);
        if ($keys !== ['byte_span', 'path', 'sha256', 'symbol'] || ! is_string($descriptor['symbol'])
            || $descriptor['symbol'] === '' || ! is_array($descriptor['byte_span']) || count($descriptor['byte_span']) !== 2
            || ! is_int($descriptor['byte_span'][0]) || ! is_int($descriptor['byte_span'][1])
            || $descriptor['byte_span'][0] < 0 || $descriptor['byte_span'][1] <= $descriptor['byte_span'][0]) {
            throw new \RuntimeException('Invalid DI source descriptor.');
        }
        $this->verifySource($descriptor);
        if ($descriptor['byte_span'][1] > filesize(edufy_runtime_path($this->selection->receipt['base_path'], $descriptor['path']))) {
            throw new \RuntimeException('DI descriptor exceeds actual source.');
        }
    }

    private function contractSources(array $values): void
    {
        foreach ($values as $value) {
            if (! is_array($value)) { continue; }
            if (isset($value['path'], $value['sha256'], $value['symbol'], $value['byte_span'])) { $this->descriptor($value); }
            else { $this->contractSources($value); }
        }
    }

    public function deny(string $reason = 'contextual_path_not_admitted_v1'): never
    {
        $this->trace->record('di_context', ['record' => null, 'phase' => 'rejection', 'runtime' => $this->selection->runtime(),
            'process' => $this->selection->process(), 'revision' => $this->selection->receipt['revision'] ?? null,
            'provider' => null, 'registration_phase' => $this->scope->phase(), 'target' => null, 'parameter' => null,
            'selector' => null, 'factory_class' => null, 'factory_method' => null, 'registration_source' => null,
            'factory_source' => null, 'target_source' => null,
            'source_index_sha256' => $this->selection->composition()['di_admission']['audit']['sha256'] ?? null,
            'capability' => 'runtime.di.contextual.registration', 'disposition' => null, 'reason' => $reason]);
        throw new CapabilityUnavailable('runtime.di.contextual.registration', $this->selection->runtime(), $reason);
    }

    public function classEntry(string $class): array
    {
        $path = $this->classmap[$class] ?? null;
        if (! is_string($path)) {
            $this->deny('class_not_in_di_source_index');
        }
        $relative = $this->relative($path);
        $source = ['path' => $relative, 'sha256' => $this->audit['files'][$relative] ?? ''];
        $this->verifySource($source);
        return ['source' => $source];
    }

    public function beforeClass(string $class): void
    {
        $this->classEntry($class);
        $reflection = new \ReflectionClass($class);
        if ($reflection->implementsInterface(\Illuminate\Contracts\Container\SelfBuilding::class)) {
            $this->deny('self_building_not_admitted_v1');
        }
        $this->indexedAttributes($reflection, $class, 'class');
        if (($constructor = $reflection->getConstructor()) !== null) {
            $this->parameters($constructor);
        }
    }

    public function member(string $symbol): array
    {
        if (! str_contains($symbol, '::')) {
            $this->deny('unindexed_function_callable');
        }
        [$class, $method] = explode('::', $symbol, 2);
        $this->classEntry($class);
        $reflection = new \ReflectionMethod($class, $method);
        $this->parameters($reflection);
        return ['source' => ['path' => $this->relative($reflection->getFileName()),
            'sha256' => $this->audit['files'][$this->relative($reflection->getFileName())]]];
    }

    public function parameters(\ReflectionFunctionAbstract $reflection): void
    {
        $path = $this->relative($reflection->getFileName());
        $this->verifySource(['path' => $path, 'sha256' => $this->audit['files'][$path] ?? '']);
        $symbol = $reflection instanceof \ReflectionMethod
            ? $reflection->getDeclaringClass()->getName().'::'.$reflection->getName()
            : ($reflection->isAnonymous() ? 'closure@'.$reflection->getStartLine() : $reflection->getName());
        $this->indexedAttributes($reflection, $symbol, 'method');
        foreach ($reflection->getParameters() as $parameter) {
            $this->indexedAttributes($parameter, $symbol, 'parameter', $parameter->getName(), $path);
        }
    }

    private function indexedAttributes(object $reflection, string $symbol, string $scope, ?string $parameter = null, ?string $path = null): void
    {
        $path ??= $this->relative($reflection->getFileName());
        $rows = array_values(array_filter($this->audit['attributes'], static fn (array $row): bool => $row['path'] === $path
            && $row['symbol'] === $symbol && $row['scope'] === $scope && $row['parameter'] === $parameter));
        usort($rows, static fn (array $a, array $b): int => $a['ordinal'] <=> $b['ordinal']);
        $names = array_map(static fn (\ReflectionAttribute $attribute): string => $attribute->getName(), $reflection->getAttributes());
        if ($names !== array_column($rows, 'identity')) {
            $this->deny('attribute_index_mismatch');
        }
        $this->attributes($names, $scope);
    }

    public function beforeCallable(mixed $callback, ?string $defaultMethod): void
    {
        if ($callback instanceof \Closure) {
            $this->parameters(new \ReflectionFunction($callback));
            return;
        }
        if (is_array($callback) && count($callback) === 2) {
            [$class, $method] = $callback;
            $class = is_object($class) ? $class::class : $class;
        } elseif (is_string($callback) && str_contains($callback, '@')) {
            [$class, $method] = explode('@', $callback, 2);
        } elseif (is_string($callback) && str_contains($callback, '::')) {
            [$class, $method] = explode('::', $callback, 2);
        } elseif (is_string($callback) && $defaultMethod !== null) {
            $class = $callback;
            $method = $defaultMethod;
        } elseif (is_object($callback)) {
            $class = $callback::class;
            $method = '__invoke';
        } elseif (is_string($callback)) {
            $this->member($callback);
            $this->parameters(new \ReflectionFunction($callback));
            return;
        } else {
            $this->deny('unsupported_callable');
        }
        if (! is_string($class) || ! is_string($method)) {
            $this->deny('unsupported_callable');
        }
        $this->classEntry($class);
        // Check the index before Reflection can autoload the declaring class.
        $this->member($class.'::'.$method);
        $this->parameters(new \ReflectionMethod($class, $method));
    }

    public function reflectionAttributes(array $attributes): void
    {
        foreach ($attributes as $attribute) {
            $scope = match ($attribute->getTarget()) {
                \Attribute::TARGET_CLASS => 'class', \Attribute::TARGET_PROPERTY => 'property',
                \Attribute::TARGET_PARAMETER => 'parameter', \Attribute::TARGET_METHOD => 'method', default => 'unknown',
            };
            $this->attributes([$attribute->getName()], $scope);
        }
    }

    private function attributes(array $names, string $scope): void
    {
        $metadata = [
            'Illuminate\\Database\\Eloquent\\Attributes\\Table' => ['vendor/laravel/framework/src/Illuminate/Database/Eloquent/Attributes/Table.php', '8c413956cc7d3affc6d131078fb186b9372fd6aaea75f9b848be41b395ac911d'],
            'Edufy\\Kernel\\Lifecycle\\PersonalData' => ['packages/kernel/src/Platform/Contracts/PersonalData.php', '51ad7c4201d7a543127d62877e0c5bc1802a695804199bea67344be9b44b045e'],
        ];
        foreach ($names as $name) {
            if (in_array($name, ['Attribute', 'SensitiveParameter', 'Deprecated', 'Override', 'ReturnTypeWillChange', 'AllowDynamicProperties'], true)) { continue; }
            if (! isset($metadata[$name]) || $scope !== 'class') { $this->deny('attribute_not_admitted_v1'); }
            [$path, $hash] = $metadata[$name];
            $entry = $this->classEntry($name);
            if ($entry['source'] !== ['path' => $path, 'sha256' => $hash]) { $this->deny('metadata_declaration_identity_mismatch'); }
            // Exact declaration bytes are proved before reflecting/autoloading the type.
            $reflection = new \ReflectionClass($name);
            $declarations = $reflection->getAttributes();
            if ($reflection->getParentClass() !== false || $reflection->getInterfaceNames() !== [] || $reflection->getTraitNames() !== []
                || count($declarations) !== 1 || $declarations[0]->getName() !== 'Attribute'
                || $declarations[0]->getArguments() !== [\Attribute::TARGET_CLASS]
                || array_filter($reflection->getMethods(), static fn (\ReflectionMethod $method): bool => $method->getName() !== '__construct') !== []) {
                $this->deny('metadata_declaration_scope_or_behavior_mismatch');
            }
        }
    }

    public function suppliedInstance(string $abstract, mixed $value, RuntimeApplication $app, array $trace, ?array $factoryRecipe): void
    {
        $caller = $trace[0];
        $frame = $trace[1] ?? [];
        $path = $this->relative($caller['file'] ?? '');
        $this->verifySource(['path' => $path, 'sha256' => $this->audit['files'][$path] ?? '']);
        if ($path === 'vendor/laravel/framework/src/Illuminate/Routing/RoutingServiceProvider.php' && $abstract === 'routes'
            && ($factoryRecipe['abstract'] ?? null) === 'url'
            && ($factoryRecipe['enclosing_symbol'] ?? null) === 'Illuminate\\Routing\\RoutingServiceProvider::registerUrlGenerator') {
            $this->witness($factoryRecipe['source'], $factoryRecipe['closure_witness']['byte_span'], $caller);
            if ($value !== $app->make('router')->getRoutes()) { $this->deny('routing_routes_instance_identity_mismatch'); }
            return;
        }
        $application = 'vendor/laravel/framework/src/Illuminate/Foundation/Application.php';
        $method = $frame['function'] ?? '';
        $class = $frame['class'] ?? null;
        if ($path === 'vendor/laravel/framework/src/Illuminate/Foundation/Http/Kernel.php'
            && str_starts_with($method, '{closure:Illuminate\\Foundation\\Http\\Kernel::dispatchToRouter():')) {
            $method = 'dispatchToRouter';
        }
        $finite = [];
        if ($path === $application) {
            $finite = match ($method) {
                'registerBaseBindings' => ['app', \Illuminate\Container\Container::class],
                'bindPathsInContainer' => ['path', 'path.base', 'path.config', 'path.database', 'path.public', 'path.resources', 'path.storage'],
                'useAppPath' => ['path'], 'useBootstrapPath' => ['path.bootstrap'], 'useConfigPath' => ['path.config'],
                'useDatabasePath' => ['path.database'], 'useLangPath' => ['path.lang'], 'usePublicPath' => ['path.public'],
                'useStoragePath' => ['path.storage'], 'configurationIsCached' => ['config_loaded_from_cache'],
                'routesAreCached' => ['routes.cached'], 'eventsAreCached' => ['events.cached'], default => [],
            };
            if (in_array($abstract, ['app', \Illuminate\Container\Container::class], true) && $value !== $app) { $this->deny('base_instance_identity_mismatch'); }
            if (str_starts_with($abstract, 'path') && ! is_string($value)) { $this->deny('path_instance_type_mismatch'); }
            if (in_array($abstract, ['config_loaded_from_cache', 'routes.cached', 'events.cached'], true) && ! is_bool($value)) { $this->deny('cache_flag_instance_type_mismatch'); }
        } elseif ($path === 'app/Runtime/RuntimeApplication.php' && $method === '__construct') {
            $values = [RuntimeSelection::class => $app->selection, CompositionManifest::class => $app->composition,
                CacheIdentity::class => $app->cacheIdentity, RegistrationScope::class => $app->registrationScope,
                CompositionTrace::class => $app->compositionTrace];
            if (! array_key_exists($abstract, $values) || $value !== $values[$abstract]) { $this->deny('runtime_base_instance_identity_mismatch'); }
            $finite = array_keys($values);
        } elseif ($path === 'vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/LoadConfiguration.php' && $method === 'bootstrap') {
            $finite = ['config', 'config_loaded_from_cache'];
            if (($abstract === 'config' && ! $value instanceof \Illuminate\Config\Repository)
                || ($abstract === 'config_loaded_from_cache' && ! is_bool($value))) { $this->deny('config_instance_type_mismatch'); }
        } elseif (($path === 'vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/SetRequestForConsole.php' && $method === 'bootstrap')
            || ($path === 'vendor/laravel/framework/src/Illuminate/Foundation/Http/Kernel.php' && in_array($method, ['sendRequestThroughRouter', 'dispatchToRouter'], true))) {
            $finite = ['request'];
            if (! $value instanceof \Illuminate\Http\Request) { $this->deny('request_instance_type_mismatch'); }
        }
        if (in_array($abstract, $finite, true) && is_string($class)) {
            $reflection = new \ReflectionMethod($class, $method);
            if ($this->relative($reflection->getFileName()) !== $path || $caller['line'] < $reflection->getStartLine()
                || $caller['line'] > $reflection->getEndLine()) { $this->deny('instance_source_method_mismatch'); }
            return;
        }
        // Other explicit values require the exact authenticated instance call site,
        // not merely an indexed caller class or a namespace membership.
        foreach ($this->audit['members'] as $row) {
            if ($row['dispatch'] === 'instance_di' && $row['member'] === 'instance' && $row['path'] === $path) {
                $bytes = file_get_contents(edufy_runtime_path($this->selection->receipt['base_path'], $path));
                $start = substr_count(substr($bytes, 0, $row['call_span'][0]), "\n") + 1;
                $end = substr_count(substr($bytes, 0, $row['call_span'][1]), "\n") + 1;
                if ($caller['line'] >= $start && $caller['line'] <= $end) {
                    $this->witness(['path' => $row['path'], 'sha256' => $row['sha256']], $row['call_span'], $caller);
                    if (is_object($value)) { $this->beforeClass($value::class); }
                    return;
                }
            }
        }
        $this->deny('supplied_instance_source_not_admitted');
    }

    public function relative(string $path): string
    {
        $base = $this->selection->receipt['base_path'].'/';
        if (! str_starts_with($path, $base)) {
            $this->deny('foreign_di_source');
        }
        return substr($path, strlen($base));
    }

    public function witness(array $source, array $span, array $caller): void
    {
        $this->verifySource($source);
        if ($this->relative($caller['file'] ?? '') !== $source['path']) {
            $this->deny('registration_call_source_mismatch');
        }
        $bytes = file_get_contents(edufy_runtime_path($this->selection->receipt['base_path'], $source['path']));
        $start = substr_count(substr($bytes, 0, $span[0]), "\n") + 1;
        $end = substr_count(substr($bytes, 0, $span[1]), "\n") + 1;
        if (($caller['line'] ?? 0) < $start || ($caller['line'] ?? 0) > $end) {
            $this->deny('registration_call_span_mismatch');
        }
    }

    public function guard(string $name, array $caller): void
    {
        $expected = $name === 'resolve_build' ? 'Illuminate\\Container\\Container::resolve' : 'Illuminate\\Container\\Container::call';
        foreach ($this->audit['guard_bridges'] as $bridge) {
            if (! isset($bridge['kind']) && ($bridge['callee']['symbol'] ?? null) === $expected) {
                $descriptor = $bridge['callee'];
                $this->witness(['path' => $descriptor['path'], 'sha256' => $descriptor['sha256']], $descriptor['byte_span'], $caller);
                return;
            }
        }
        $this->deny('missing_parent_guard_relation');
    }

    public function callback(string $api, string $abstract, \Closure $closure, RegistrationScope $scope, array $caller): void
    {
        if ($scope->phase() !== 'register') { $this->deny('callback_registration_phase_not_admitted'); }
        $provider = $scope->current();
        if ($api !== 'extend' || $abstract !== 'url' || $provider !== \Illuminate\Routing\RoutingServiceProvider::class) { $this->deny('extender_not_in_finite_relation'); }
        $matches = array_values(array_filter($this->audit['registrations'], static fn (array $row): bool => $row['api'] === $api
            && $row['abstract'] === $abstract && $row['concrete_kind'] === 'closure'));
        if (count($matches) !== 1) { $this->deny('callback_source_not_admitted'); }
        $row = $matches[0];
        $this->witness(['path' => $row['path'], 'sha256' => $row['sha256']], $row['call_span'], $caller);
        if ($row['enclosing_symbol'] !== 'Illuminate\\Routing\\RoutingServiceProvider::registerUrlGenerator') { $this->deny('extender_symbol_mismatch'); }
        $symbolClass = explode('::', $row['enclosing_symbol'], 2)[0];
        if ($symbolClass !== $provider || ! in_array($provider, $this->selection->composition()['providers'], true)) {
            $this->deny('callback_provider_mismatch');
        }
        $reflection = new \ReflectionFunction($closure);
        $witness = $row['closure_witness'];
        $names = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $reflection->getParameters());
        $captures = array_keys($reflection->getStaticVariables());
        $expectedCaptures = array_column($witness['captures'] ?? [], 'name');
        sort($captures); sort($expectedCaptures);
        if ($names !== array_column($witness['parameters'] ?? [], 'name') || $captures !== $expectedCaptures) {
            $this->deny('callback_parameters_or_captures_mismatch');
        }
        if (! is_array($witness) || $this->relative($reflection->getFileName()) !== $row['path']
            || $reflection->getStartLine() !== $witness['start_line'] || $reflection->getEndLine() !== $witness['end_line']) {
            $this->deny('callback_closure_witness_mismatch');
        }
    }

    public function registration(string $id): array
    {
        $matches = array_values(array_filter($this->audit['registrations'], static fn (array $site): bool => $site['record_id'] === $id));
        if (count($matches) !== 1) {
            $this->deny('missing_contextual_registration_witness');
        }
        return $matches[0];
    }
}

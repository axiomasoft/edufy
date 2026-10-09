#!/usr/bin/env php
<?php
declare(strict_types=1);

// Whole authoritative package inventories need bounded AST/canonicalization memory.
ini_set('memory_limit', '1024M');

// Offline build tooling: intentionally never load Composer/product autoload.php.
$project = dirname(__DIR__, 2);
$parserRoot = $project.'/vendor/nikic/php-parser/lib/PhpParser/';
spl_autoload_register(static function (string $class) use ($parserRoot): void {
    if (str_starts_with($class, 'PhpParser\\')) {
        $path = $parserRoot.str_replace('\\', '/', substr($class, 10)).'.php';
        if (is_file($path)) {
            require $path;
        }
    }
});
require __DIR__.'/source-symbols.php';
require __DIR__.'/source-di.php';

function canonical(mixed $value): string
{
    $normalize = static function (mixed $item) use (&$normalize): mixed {
        if (is_object($item) || is_array($item) && !array_is_list($item)) {
            $members = (array) $item;
            ksort($members, SORT_STRING);
            return (object) array_map($normalize, $members);
        }
        return is_array($item) ? array_map($normalize, $item) : $item;
    };
    return json_encode($normalize($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
}

final class Sites extends PhpParser\NodeVisitorAbstract
{
    public array $sites = [];
    public array $symbolicEvents = [];
    private array $stack = [];
    private array $symbols = [];
    private array $lexicalClasses = [];
    public array $lookups = [];
    public array $callbacks = [];

    public function __construct(private string $path, private ?SourceSymbols $inventory = null,
        private array $native = [], private string $sha256 = '') {}

    private function add(PhpParser\Node $node, string $kind, ?string $target, ?array $candidates = null): string
    {
        // Dependency fixtures may contain binary strings. Keep the site and bytes;
        // unsupported binary targets stay unresolved instead of dropping a PHP file.
        if ($target !== null && preg_match('//u', $target) !== 1) {
            $target = null;
        }
        $enclosing = $this->symbols ? end($this->symbols) : '<file>';
        if (preg_match('//u', $enclosing) !== 1) {
            $enclosing = '<unresolved-byte-symbol>';
        }
        $site = ['path' => $this->path, 'byte_span' => [$node->getStartFilePos(), $node->getEndFilePos() + 1],
            'token_kind' => $kind, 'resolved_target' => $target,
            'enclosing_symbol' => $enclosing];
        $lookup = null;
        if ($candidates !== null && $this->inventory !== null) {
            $symbolKind = str_ends_with($kind, 'constant') ? 'constants' : 'functions';
            $lookup = $this->inventory->lookup($candidates, $symbolKind, $this->path, $site['byte_span'], $enclosing, $this->native);
            // Exact names remain syntactic names when availability is pending. Ordered
            // fallback names require a proven winner; potential namespace shadows block it.
            $site['resolved_target'] = $lookup['selected'] ?? (count($candidates) === 1 ? $target : null);
        }
        $id = hash('sha256', canonical($site));
        if (isset($this->sites[$id])) {
            throw new RuntimeException('Duplicate AST site');
        }
        $this->sites[$id] = $site;
        if ($lookup !== null) { $this->lookups[$id] = $lookup; }
        return $id;
    }

    private function callback(PhpParser\Node\Expr\FuncCall $node): void
    {
        $hint = SourceSymbols::callbackDispatcher($node);
        if ($hint === null || !$node->name instanceof PhpParser\Node\Name
            || !in_array($hint, ['call_user_func', 'call_user_func_array'], true) || $this->inventory === null) {
            return;
        }
        $argument = $node->args[0] ?? null;
        if (!$argument instanceof PhpParser\Node\Arg || $argument->name !== null || $argument->unpack
            || !$argument->value instanceof PhpParser\Node\Scalar\String_
            || preg_match('//u', $argument->value->value) !== 1) {
            return;
        }
        $literal = $argument->value;
        $target = SourceSymbols::functionLiteral($literal->value);
        $callbackId = $this->add($literal, 'literal_function_callback', $target, $target === null ? null : [$target]);
        $dispatcherId = null;
        $stringId = null;
        foreach ($this->sites as $id => $site) {
            if ($site['byte_span'] === [$node->name->getStartFilePos(), $node->name->getEndFilePos() + 1]
                && str_replace('declaration_', '', $site['token_kind']) === 'function_call') {
                $dispatcherId = $id;
            }
            if ($site['byte_span'] === [$literal->getStartFilePos(), $literal->getEndFilePos() + 1]
                && $site['token_kind'] === 'string_target') {
                $stringId = $id;
            }
        }
        $dispatcherLookup = $this->lookups[$dispatcherId ?? ''] ?? [];
        $dispatcher = ($dispatcherLookup['status'] ?? '') === 'native' ? $dispatcherLookup['selected'] : null;
        $lookup = $this->lookups[$callbackId] ?? [];
        $eligible = $dispatcher === $hint && $target !== null
            && in_array($lookup['status'] ?? '', ['native', 'same_file_function'], true)
            && !in_array(strtolower($target), ['define', 'call_user_func', 'call_user_func_array',
                'forward_static_call', 'forward_static_call_array'], true);
        foreach ($node->args as $arg) {
            if (!$arg instanceof PhpParser\Node\Arg || $arg->name !== null || $arg->unpack) {
                $eligible = false;
            }
        }
        if ($stringId !== null && isset($this->lookups[$callbackId])) {
            // Preserve the prior physical string site and its target bytes. Only this
            // exact companion relation gives it authoritative function lookup semantics.
            $this->lookups[$stringId] = $this->lookups[$callbackId];
        }
        $this->callbacks[$callbackId] = ['path' => $this->path,
            'sha256' => $this->sha256,
            'call_span' => [$node->getStartFilePos(), $node->getEndFilePos() + 1],
            'dispatcher_site_id' => $dispatcherId, 'callback_site_id' => $callbackId,
            'dispatcher' => $dispatcher, 'spelling' => $literal->value,
            'string_site_id' => $stringId,
            'disposition' => $eligible ? 'literal_function_lookup' : 'pending_runtime_callback'];
    }

    private function pathValue(PhpParser\Node $node): ?string
    {
        if ($node instanceof PhpParser\Node\Scalar\String_) {
            return $node->value;
        }
        if ($node instanceof PhpParser\Node\Scalar\MagicConst\Dir) {
            return dirname($this->path);
        }
        if ($node instanceof PhpParser\Node\Scalar\MagicConst\File) {
            return $this->path;
        }
        if ($node instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
            $left = $this->pathValue($node->left);
            $right = $this->pathValue($node->right);
            return $left !== null && $right !== null ? $left.$right : null;
        }
        return null;
    }

    /** Names inside actual signature/property type nodes are metadata only. */
    private function metadataType(PhpParser\Node\Name $name): bool
    {
        $child = $name;
        foreach (array_reverse($this->stack) as $parent) {
            if ($parent instanceof PhpParser\Node\NullableType && $parent->type === $child
                || ($parent instanceof PhpParser\Node\UnionType || $parent instanceof PhpParser\Node\IntersectionType)
                    && in_array($child, $parent->types, true)) { $child = $parent; continue; }
            return ($parent instanceof PhpParser\Node\Param || $parent instanceof PhpParser\Node\Stmt\Property) && $parent->type === $child
                || ($parent instanceof PhpParser\Node\Stmt\ClassMethod || $parent instanceof PhpParser\Node\Stmt\Function_
                    || $parent instanceof PhpParser\Node\Expr\Closure || $parent instanceof PhpParser\Node\Expr\ArrowFunction) && $parent->returnType === $child;
        }
        return false;
    }

    public function enterNode(PhpParser\Node $node)
    {
        $parent = $this->stack ? end($this->stack) : null;
        if ($node instanceof PhpParser\Node\Stmt\ClassLike) {
            $this->lexicalClasses[] = [
                'self' => $node instanceof PhpParser\Node\Stmt\Trait_ || !isset($node->namespacedName) ? null : (string) $node->namespacedName,
                'parent' => $node instanceof PhpParser\Node\Stmt\Class_ && $node->extends !== null
                    ? (string) ($node->extends->getAttribute('resolvedName') ?? $node->extends) : null,
            ];
        }
        if ($node instanceof PhpParser\Node\Stmt\ClassLike || $node instanceof PhpParser\Node\Stmt\Function_) {
            $this->symbols[] = isset($node->namespacedName) ? (string) $node->namespacedName
                : '<anonymous@'.$node->getStartFilePos().'>';
        } elseif ($node instanceof PhpParser\Node\Stmt\ClassMethod) {
            $this->symbols[] = ($this->symbols ? end($this->symbols) : '<file>').'::'.$node->name;
        } elseif ($node instanceof PhpParser\Node\Expr\Closure || $node instanceof PhpParser\Node\Expr\ArrowFunction) {
            $this->symbols[] = ($this->symbols ? end($this->symbols) : '<file>').'::<closure@'.$node->getStartFilePos().'>';
        }
        if ($node instanceof PhpParser\Node\Name) {
            $kind = 'name';
            $resolved = $node->getAttribute('resolvedName');
            $target = $resolved === null ? null : (string) $resolved;
            if ($parent instanceof PhpParser\Node\Stmt\Namespace_ || $parent instanceof PhpParser\Node\Stmt\GroupUse) {
                $kind = 'namespace_marker';
                $target = (string) $node;
            } elseif ($parent instanceof PhpParser\Node\UseItem) {
                $kind = 'import_only';
                $group = count($this->stack) > 1 ? $this->stack[count($this->stack) - 2] : null;
                $target = ($group instanceof PhpParser\Node\Stmt\GroupUse ? $group->prefix.'\\' : '').$node;
            } elseif ($parent instanceof PhpParser\Node\Stmt\ClassLike) {
                $kind = 'inheritance';
            } elseif ($parent instanceof PhpParser\Node\Stmt\TraitUse || $parent instanceof PhpParser\Node\Stmt\TraitUseAdaptation) {
                $kind = 'trait';
            } elseif ($parent instanceof PhpParser\Node\Attribute) {
                $kind = 'attribute';
            } elseif ($parent instanceof PhpParser\Node\Expr\New_) {
                $kind = 'new';
            } elseif ($parent instanceof PhpParser\Node\Expr\ClassConstFetch) {
                $kind = strtolower((string) $parent->name) === 'class' ? 'class_string_literal' : 'class_constant';
                if ($kind === 'class_string_literal') {
                    foreach ($this->stack as $ancestor) {
                        if ($ancestor instanceof PhpParser\Node\Arg) {
                            $kind = 'class_string_consumed';
                        }
                    }
                }
            } elseif ($parent instanceof PhpParser\Node\Expr\StaticCall || $parent instanceof PhpParser\Node\Expr\StaticPropertyFetch) {
                $kind = 'static_access';
            } elseif ($parent instanceof PhpParser\Node\Expr\Instanceof_) {
                $kind = 'instanceof';
            } elseif ($parent instanceof PhpParser\Node\Expr\FuncCall) {
                $kind = 'function_call';
            } elseif ($parent instanceof PhpParser\Node\Expr\ConstFetch) {
                $kind = 'constant';
                if (($node->isUnqualified() || $node->isFullyQualified())
                    && in_array(strtolower((string) $node), ['null', 'true', 'false'], true)) {
                    $target = strtolower((string) $node);
                }
            } else {
                $kind = $this->metadataType($node) ? 'type_metadata_name' : 'type';
            }
            if (in_array(strtolower((string) $node), ['self', 'static', 'parent'], true)) {
                // Trait consumers and late static binding are deliberately unresolved.
                $lexical = $this->lexicalClasses ? end($this->lexicalClasses) : [];
                $target = $lexical[strtolower((string) $node)] ?? null;
            }
            if (!in_array($kind, ['inheritance', 'trait', 'attribute', 'type', 'type_metadata_name', 'import_only', 'namespace_marker'], true)) {
                foreach ($this->stack as $ancestor) {
                    if ($ancestor instanceof PhpParser\Node\Param || $ancestor instanceof PhpParser\Node\Stmt\Property
                        || $ancestor instanceof PhpParser\Node\Stmt\ClassConst || $ancestor instanceof PhpParser\Node\Attribute) {
                        $kind = 'declaration_'.$kind;
                        break;
                    }
                }
            }
            $candidates = null;
            if (in_array(str_replace('declaration_', '', $kind), ['function_call', 'constant'], true)) {
                if ($kind === 'constant' || $kind === 'declaration_constant') {
                    $literal = strtolower((string) $node);
                    if (in_array($literal, ['null', 'true', 'false'], true)
                        && ($node->isUnqualified() || $node->isFullyQualified())) {
                        $candidates = [$literal];
                    }
                }
                if ($candidates === null) {
                    $candidates = $resolved !== null ? [(string) $resolved]
                        : [(string) $node->getAttribute('namespacedName'), (string) $node];
                }
            }
            $this->add($node, $kind, $target, $candidates);
        }
        if ($node instanceof PhpParser\Node\Expr\Include_) {
            $include = $this->pathValue($node->expr);
            if ($include !== null && str_starts_with($include, './')) {
                $include = substr($include, 2);
            }
            $this->add($node, 'include', $include);
        }
        if (($node instanceof PhpParser\Node\Expr\New_ || $node instanceof PhpParser\Node\Expr\StaticCall
            || $node instanceof PhpParser\Node\Expr\StaticPropertyFetch || $node instanceof PhpParser\Node\Expr\ClassConstFetch
            || $node instanceof PhpParser\Node\Expr\Instanceof_)
            && !$node->class instanceof PhpParser\Node\Name && !$node->class instanceof PhpParser\Node\Stmt\Class_) {
            $this->add($node->class, 'dynamic_class', $node->class instanceof PhpParser\Node\Scalar\String_ ? ltrim($node->class->value, '\\') : null);
        }
        if ($node instanceof PhpParser\Node\Expr\FuncCall && !$node->name instanceof PhpParser\Node\Name) {
            $literal = $node->name instanceof PhpParser\Node\Scalar\String_ && preg_match('//u', $node->name->value) === 1
                ? ltrim($node->name->value, '\\') : null;
            $this->add($node->name, 'dynamic_function', $literal, $literal === null ? null : [$literal]);
        }
        if (($node instanceof PhpParser\Node\Expr\MethodCall || $node instanceof PhpParser\Node\Expr\NullsafeMethodCall
            || $node instanceof PhpParser\Node\Expr\StaticCall) && $node->name instanceof PhpParser\Node\Expr) {
            $this->add($node->name, 'dynamic_method', null);
        }
        if ($node instanceof PhpParser\Node\Scalar\String_ && str_contains($node->value, '\\')) {
            $call = count($this->stack) > 1 ? $this->stack[count($this->stack) - 2] : null;
            // Event facade listen's first literal is an event identifier, not class resolution.
            $symbolicEvent = $parent instanceof PhpParser\Node\Arg && $call instanceof PhpParser\Node\Expr\StaticCall
                && $call->class instanceof PhpParser\Node\Name && $call->name instanceof PhpParser\Node\Identifier
                && (string) ($call->class->getAttribute('resolvedName') ?? $call->class) === 'Illuminate\\Support\\Facades\\Event'
                && strtolower((string) $call->name) === 'listen' && ($call->args[0] ?? null) === $parent;
            $this->add($node, $symbolicEvent ? 'event_name_literal' : 'string_target', ltrim($node->value, '\\'));
        }
        if ($node instanceof PhpParser\Node\Expr\FuncCall || $node instanceof PhpParser\Node\Expr\MethodCall
            || $node instanceof PhpParser\Node\Expr\StaticCall) {
            $name = strtolower((string) ($node->name instanceof PhpParser\Node\Expr ? '' : $node->name));
            if ($node instanceof PhpParser\Node\Expr\StaticCall && $node->class instanceof PhpParser\Node\Name
                && (string) ($node->class->getAttribute('resolvedName') ?? $node->class) === 'Illuminate\\Support\\Facades\\Event'
                && $name === 'listen' && ($node->args[0]->value ?? null) instanceof PhpParser\Node\Scalar\String_) {
                $this->symbolicEvents[] = $node->args[0]->value->value;
            }
            if (in_array($name, ['app', 'resolve', 'make', 'makewith', 'get', 'bind', 'singleton', 'scoped',
                'instance', 'alias', 'register', 'commands', 'listen', 'policy', 'morphmap'], true)) {
                foreach ($node->args as $arg) {
                    if ($arg instanceof PhpParser\Node\Arg && !$arg->value instanceof PhpParser\Node\Expr\ClassConstFetch) {
                        if ($node instanceof PhpParser\Node\Expr\StaticCall && $node->class instanceof PhpParser\Node\Name
                            && (string) ($node->class->getAttribute('resolvedName') ?? $node->class) === 'Illuminate\\Support\\Facades\\Event'
                            && $name === 'listen' && ($node->args[0] ?? null) === $arg
                            && $arg->value instanceof PhpParser\Node\Scalar\String_) {
                            continue;
                        }
                        $target = $arg->value instanceof PhpParser\Node\Scalar\String_ ? ltrim($arg->value->value, '\\') : null;
                        $this->add($arg, 'resolver_argument', $target);
                    }
                }
            }
        }
        $this->stack[] = $node;
        return null;
    }

    public function leaveNode(PhpParser\Node $node)
    {
        if ($node instanceof PhpParser\Node\Expr\FuncCall) { $this->callback($node); }
        array_pop($this->stack);
        if ($node instanceof PhpParser\Node\Stmt\ClassLike) {
            array_pop($this->lexicalClasses);
        }
        if ($node instanceof PhpParser\Node\Stmt\ClassLike || $node instanceof PhpParser\Node\Stmt\Function_
            || $node instanceof PhpParser\Node\Stmt\ClassMethod || $node instanceof PhpParser\Node\Expr\Closure
            || $node instanceof PhpParser\Node\Expr\ArrowFunction) {
            array_pop($this->symbols);
        }
        return null;
    }
}

try {
    $inputBytes = ($argv[1] ?? null) === '--input' ? file_get_contents($argv[2]) : stream_get_contents(STDIN);
    $input = json_decode($inputBytes, true, 512, JSON_THROW_ON_ERROR);
    $root = realpath($input['root']);
    if ($root === false || !str_starts_with($root.'/', $project.'/')) {
        throw new RuntimeException('Scan root must remain inside Edufy');
    }
    $parser = (new PhpParser\ParserFactory())->createForVersion(PhpParser\PhpVersion::fromString('8.5'));
    $result = ['php_files' => [], 'sites' => []];
    $declarations = ['classes' => [], 'symbolic_events' => [], 'di_methods' => [], 'di_origins' => [], 'di_properties' => [], 'di_functions' => [], 'di_branches' => [], 'di_operands' => [], 'di_runs' => [], 'di_assignments' => [], 'di_property_maps' => [], 'file_ast' => [], 'di_closures' => []];
    $di = ['schema_version' => 1, 'files' => [], 'members' => [], 'registrations' => [], 'attributes' => [], 'guard_bridges' => []];
    $diMethods = [];
    $mode = $input['mode'] ?? 'scan';
    $inventory = new SourceSymbols('', '');
    $native = ['functions' => [], 'constants' => []];
    $nativeInput = $input['native'] ?? ['functions' => get_defined_functions()['internal'],
        'constants' => array_merge(...array_values(array_map('array_keys', array_filter(get_defined_constants(true),
            static fn ($key): bool => $key !== 'user', ARRAY_FILTER_USE_KEY))))];
    foreach (['functions', 'constants'] as $kind) {
        foreach ($nativeInput[$kind] as $name) { $native[$kind][SourceSymbols::key($name, $kind)] = $name; }
    }
    foreach (['null', 'true', 'false'] as $name) { $native['constants'][$name] = $name; }
    $symbolFiles = [];
    if ($mode !== 'declarations') {
        foreach ($input['paths'] as $path) {
            if (!is_string($path) || str_contains($path, '\\') || str_starts_with($path, '/')
                || preg_match('~(^|/)\.\.?(/|$)~', $path) || realpath($root.'/'.$path) !== $root.'/'.$path) {
                throw new RuntimeException('Unsafe PHP scan path');
            }
            $bytes = file_get_contents($root.'/'.$path);
            $sha256 = hash('sha256', $bytes);
            $symbolFiles[$path] = $sha256;
            try {
                $ast = $parser->parse($bytes) ?? [];
                $traverser = new PhpParser\NodeTraverser();
                $traverser->addVisitor(new PhpParser\NodeVisitor\NameResolver(null, ['replaceNodes' => false]));
                $traverser->addVisitor($collector = new SourceSymbols($path, $sha256));
                $traverser->traverse($ast);
                foreach (['functions', 'constants'] as $kind) {
                    foreach ($collector->{$kind} as $name => $entries) {
                        $inventory->{$kind}[$name] = array_merge($inventory->{$kind}[$name] ?? [], $entries);
                    }
                }
                $inventory->runtimeProducers = array_merge($inventory->runtimeProducers, $collector->runtimeProducers);
                $inventory->hasGoto += $collector->hasGoto;
            } catch (PhpParser\Error $error) {
                if ($mode === 'symbols') { throw $error; }
            }
        }
    }
    foreach ($input['paths'] as $path) {
        if (!is_string($path) || str_contains($path, '\\') || str_starts_with($path, '/')
            || preg_match('~(^|/)\.\.?(/|$)~', $path) || realpath($root.'/'.$path) !== $root.'/'.$path) {
            throw new RuntimeException('Unsafe PHP scan path');
        }
        $bytes = file_get_contents($root.'/'.$path);
        $visitor = new Sites($path, $mode === 'declarations' ? null : $inventory, $native, hash('sha256', $bytes));
        $status = 'parsed';
        try {
            $ast = $parser->parse($bytes);
            $resolver = new PhpParser\NodeTraverser();
            $resolver->addVisitor(new PhpParser\NodeVisitor\NameResolver(null, ['replaceNodes' => false]));
            $ast = $resolver->traverse($ast ?? []);
            $traverser = new PhpParser\NodeTraverser();
            $traverser->addVisitor($visitor);
            $traverser->addVisitor($diVisitor = new SourceDI($path, hash('sha256', $bytes), $bytes, $mode === 'declarations' && !($input['class_families_only'] ?? false)));
            $traverser->traverse($ast);
            if (($input['mode'] ?? 'scan') === 'declarations') {
                foreach ((new PhpParser\NodeFinder())->findInstanceOf($ast, PhpParser\Node\Stmt\ClassLike::class) as $class) {
                    if (!isset($class->namespacedName)) { continue; }
                    $methods = [];
                    foreach ($class->getMethods() as $method) {
                        $methods[strtolower((string) $method->name)] = ['public' => $method->isPublic(), 'abstract' => $method->isAbstract(), 'static' => $method->isStatic(), 'private' => $method->isPrivate()];
                    }
                    $traits = [];
                    $aliases = [];
                    $precedence = [];
                    foreach ($class->stmts as $statement) {
                        if ($statement instanceof PhpParser\Node\Stmt\TraitUse) {
                            foreach ($statement->traits as $trait) { $traits[] = (string) ($trait->getAttribute('resolvedName') ?? $trait); }
                            foreach ($statement->adaptations as $adaptation) {
                                if ($adaptation instanceof PhpParser\Node\Stmt\TraitUseAdaptation\Alias) {
                                    $aliases[] = ['method' => strtolower((string) $adaptation->method),
                                        'name' => $adaptation->newName === null ? null : strtolower((string) $adaptation->newName),
                                        'public' => $adaptation->newModifier === null ? null : $adaptation->newModifier === PhpParser\Modifiers::PUBLIC,
                                        'trait' => $adaptation->trait === null ? null : (string) ($adaptation->trait->getAttribute('resolvedName') ?? $adaptation->trait)];
                                } else {
                                    $precedence[] = ['trait' => (string) ($adaptation->trait->getAttribute('resolvedName') ?? $adaptation->trait),
                                        'method' => strtolower((string) $adaptation->method), 'instead_of' => array_map(static fn ($name): string => (string) ($name->getAttribute('resolvedName') ?? $name), $adaptation->insteadof)];
                                }
                            }
                        }
                    }
                    $declarations['classes'][(string) $class->namespacedName] = ['path' => $path,
                        'kind' => $class instanceof PhpParser\Node\Stmt\Class_ ? 'class' : ($class instanceof PhpParser\Node\Stmt\Trait_ ? 'trait' : 'interface'),
                        'abstract' => $class instanceof PhpParser\Node\Stmt\Class_ && $class->isAbstract(),
                        'final' => $class instanceof PhpParser\Node\Stmt\Class_ && $class->isFinal(),
                        'parent' => $class instanceof PhpParser\Node\Stmt\Class_ && $class->extends !== null
                            ? (string) ($class->extends->getAttribute('resolvedName') ?? $class->extends) : null,
                        'interfaces' => array_map(static fn ($name): string => (string) ($name->getAttribute('resolvedName') ?? $name), $class instanceof PhpParser\Node\Stmt\Class_ ? $class->implements : ($class instanceof PhpParser\Node\Stmt\Interface_ ? $class->extends : [])),
                        'attributes' => SourceDI::fingerprint($class->attrGroups),
                        'traits' => $traits, 'aliases' => $aliases, 'precedence' => $precedence, 'methods' => (object) $methods];
                }
                $declarations['symbolic_events'][$path] = $visitor->symbolicEvents;
                if ($path === 'vendor/composer/autoload_files.php') { $declarations['file_ast'][$path] = SourceDI::fingerprint($ast); }
            }
        } catch (PhpParser\Error $error) {
            if (($input['mode'] ?? 'scan') === 'declarations') { throw $error; }
            $status = 'parse_error';
            $visitor->sites = [];
        }
        ksort($visitor->sites);
        $result['php_files'][$path] = ['sha256' => hash('sha256', $bytes), 'parse_status' => $status,
            'sites_digest' => hash('sha256', canonical((object) $visitor->sites)), 'site_ids' => array_keys($visitor->sites)];
        $result['sites'] += $visitor->sites;
        $di['files'][$path] = hash('sha256', $bytes);
        if ($status === 'parsed') {
            $di['members'] += $diVisitor->joinedMembers($visitor->sites);
            $di['registrations'] += $diVisitor->registrations;
            $di['attributes'] += $diVisitor->attributes;
            $diMethods += $diVisitor->methods;
            $declarations['di_origins'] = array_merge($declarations['di_origins'], $diVisitor->origins);
            $declarations['di_properties'] += $diVisitor->properties;
            $declarations['di_functions'] += $diVisitor->functions;
            $declarations['di_branches'] = array_merge($declarations['di_branches'], $diVisitor->branches);
            $declarations['di_operands'] += $diVisitor->operands;
            $declarations['di_runs'] = array_merge($declarations['di_runs'], $diVisitor->runs);
            $declarations['di_assignments'] = array_merge($declarations['di_assignments'], $diVisitor->assignments);
            $declarations['di_property_maps'] += $diVisitor->propertyMaps;
            $declarations['di_closures'] = array_merge($declarations['di_closures'], $diVisitor->closures);
        }
        $inventory->lookups += $visitor->lookups;
        $inventory->callbacks += $visitor->callbacks;
    }
    ksort($result['php_files']);
    ksort($result['sites']);
    // Relays and bridges are fresh AST relations across the complete scanned subject.
    $diMethodIdentities = [];
    foreach ($diMethods as $symbol => $method) { $diMethodIdentities[strtolower($symbol)] = $method; }
    $container = 'illuminate\\container\\container::';
    foreach ($di['registrations'] as &$registration) {
        foreach (['singleton' => ['bind'], 'scoped' => ['singleton', 'bind'], 'bind' => [], 'extend' => [], 'alias' => [], 'registerContextual' => []][$registration['api']] ?? [] as $relay) {
            foreach ($di['members'] as $member) {
                $expected = $relay === 'singleton' ? 'scoped' : ($registration['api'] === 'scoped' ? 'singleton' : $registration['api']);
                if (strtolower($member['enclosing_symbol']) === $container.strtolower($expected) && strtolower($member['member'] ?? '') === $relay) {
                    $registration['relay_sites'][] = ['path' => $member['path'], 'sha256' => $member['sha256'], 'symbol' => $member['enclosing_symbol'], 'byte_span' => $member['call_span']];
                }
            }
        }
        if ($registration['concrete_kind'] === 'class' && isset($diMethodIdentities[$container.'getclosure'])) { $registration['relay_sites'][] = $diMethodIdentities[$container.'getclosure']['descriptor']; }
    }
    unset($registration);
    $structuralRecords = $input['records'] ?? [];
    $declarations['records'] = $structuralRecords;
    $propertyRegistrations = [];
    foreach ($di['registrations'] as $registration) {
        if ($registration['enclosing_symbol'] !== 'Illuminate\Foundation\Application::register'
            || !in_array($registration['api'], ['bind', 'singleton'], true) || $registration['abstract'] !== null
            || $registration['concrete_kind'] !== null) { continue; }
        foreach ($structuralRecords as $record) {
            if ($record['kind'] !== 'provider') { continue; }
            $field = $registration['api'] === 'bind' ? 'bindings' : 'singletons';
            $property = $declarations['di_property_maps'][$record['target'].'::$'.$field] ?? null;
            if ($property === null) { continue; }
            foreach ($property['items'] as $abstract => $concrete) {
                $expanded = array_replace($registration, ['abstract' => $abstract, 'concrete' => $concrete, 'concrete_kind' => 'class',
                    'relay_sites' => [...$registration['relay_sites'], $property['descriptor']]]);
                $propertyRegistrations[] = $expanded;
            }
        }
    }
    foreach ($di['registrations'] as $registration) {
        if ($registration['enclosing_symbol'] !== 'Illuminate\Foundation\Providers\ArtisanServiceProvider::registerCommands'
            || $registration['api'] !== 'singleton' || $registration['abstract'] !== null) { continue; }
        foreach (['commands', 'devCommands'] as $field) {
            $property = $declarations['di_property_maps']['Illuminate\Foundation\Providers\ArtisanServiceProvider::$'.$field] ?? null;
            if ($property === null) { continue; }
            foreach ($property['items'] as $name => $class) {
                if (isset($diMethods['Illuminate\Foundation\Providers\ArtisanServiceProvider::register'.$name.'Command'])) { continue; }
                $wrapper = $diMethodIdentities['illuminate\container\container::getclosure']['descriptor'] ?? null;
                if ($wrapper === null) { continue; }
                $propertyRegistrations[] = array_replace($registration, ['abstract' => $class, 'concrete' => $class, 'concrete_kind' => 'class',
                    'relay_sites' => [...$registration['relay_sites'], $property['descriptor'], $wrapper]]);
            }
        }
    }
    $di['registrations'] = [...array_values($di['registrations']), ...$propertyRegistrations];
    foreach ($di['registrations'] as &$registration) {
        if ($registration['api'] === 'registerContextual') { continue; }
        $matches = [];
        foreach ($structuralRecords as $record) {
            if (!in_array($record['kind'], ['binding', 'alias'], true)
                ) { continue; }
            $sourceMatches = ($record['source']['path'] ?? null) === $registration['path']
                && ($record['source']['sha256'] ?? null) === $registration['sha256'];
            foreach ($registration['relay_sites'] as $relay) {
                if (str_contains($relay['symbol'], '::$') && ($record['source']['path'] ?? null) === $relay['path']
                    && ($record['source']['sha256'] ?? null) === $relay['sha256']) { $sourceMatches = true; }
            }
            if (!$sourceMatches) { continue; }
            if ($record['kind'] === 'binding'
                && ($record['abstract'] ?? $record['target']) === $registration['abstract']
                && ($record['concrete'] ?? null) === $registration['concrete']
                && ($record['lifetime'] ?? 'bind') === $registration['api']) { $matches[] = $record['id']; }
            if ($record['kind'] === 'alias' && $registration['api'] === 'alias'
                && $record['class'] === $registration['abstract'] && $record['target'] === $registration['concrete']) { $matches[] = $record['id']; }
        }
        if (count($matches) === 1) { $registration['record_id'] = $matches[0]; }
        elseif (count($matches) > 1) { throw new RuntimeException('Ambiguous source registration record join'); }
    }
    unset($registration);
    $joinedRegistrations = [];
    foreach ($di['registrations'] as $registration) { $joinedRegistrations[hash('sha256', canonical($registration))] = $registration; }
    $di['registrations'] = $joinedRegistrations;
    $guardNames = ['assertDIIntegrity', 'resolve', 'build', 'call', 'resolveDependencies', 'getContextualConcrete', 'findInContextualBindings', 'when', 'addContextualBinding', 'whenHasAttribute', 'afterResolvingAttribute', 'resolveFromAttribute', 'fireAfterResolvingAttributeCallbacks', 'resolveConcreteFromAttributes'];
    $guards = [];
    foreach ($guardNames as $name) { if (isset($diMethodIdentities['app\\runtime\\runtimeapplication::'.strtolower($name)])) { $guards[] = $diMethodIdentities['app\\runtime\\runtimeapplication::'.strtolower($name)]['descriptor']; } }
    if (count($guards) === count($guardNames)) {
        foreach ($di['members'] as $id => $member) {
            $build = strtolower($member['enclosing_symbol']) === $container.'resolve' && strtolower($member['member'] ?? '') === 'build';
            $call = strtolower($member['enclosing_symbol']) === $container.'call' && strtolower($member['static_class'] ?? '') === 'illuminate\\container\\boundmethod' && strtolower($member['member'] ?? '') === 'call';
            if ($build || $call) {
                $bridge = ['entry' => $diMethodIdentities['app\\runtime\\runtimeapplication::'.($build ? 'build' : 'call')]['descriptor'],
                    'callee' => ['path' => $member['path'], 'sha256' => $member['sha256'], 'symbol' => $member['enclosing_symbol'], 'byte_span' => $member['call_span']], 'static_site_id' => $id, 'guard_descriptors' => $guards];
                $di['guard_bridges'][hash('sha256', canonical($bridge))] = $bridge;
            }
        }
    }
    if (is_file($root.'/architecture/composition/runtime-di-bindings.json') || isset($input['recipes'])) {
        $recipeData = is_file($root.'/architecture/composition/runtime-di-bindings.json')
            ? json_decode(file_get_contents($root.'/architecture/composition/runtime-di-bindings.json'), true, 512, JSON_THROW_ON_ERROR)
            : $input['recipes'];
        $di['guard_bridges'] += SourceDI::relations($di, $declarations, $diMethods, $recipeData['recipes'] ?? []);
    }
    foreach (['files', 'members', 'registrations', 'attributes', 'guard_bridges'] as $map) { ksort($di[$map]); $di[$map] = (object) $di[$map]; }
    $result['di'] = $di;
    $declarations['di_methods'] = (object) $diMethods;
    $result['php_files'] = (object) $result['php_files'];
    $result['sites'] = (object) $result['sites'];
    if (($input['mode'] ?? 'scan') === 'declarations') {
        $declarations['classes'] = (object) $declarations['classes'];
        $declarations['symbolic_events'] = (object) $declarations['symbolic_events'];
        echo canonical(($input['class_families_only'] ?? false) ? ['classes' => $declarations['classes'], 'di_methods' => $declarations['di_methods']] : $declarations)."\n";
    } elseif (in_array($mode, ['symbols', 'analysis'], true)) {
        ksort($inventory->functions);
        ksort($inventory->constants);
        ksort($inventory->lookups);
        ksort($inventory->callbacks);
        ksort($symbolFiles);
        $symbols = ['schema_version' => 1, 'php_files' => (object) $symbolFiles,
            'functions' => (object) $inventory->functions, 'constants' => (object) $inventory->constants,
            'runtime_producers' => $inventory->runtimeProducers, 'lookups' => (object) $inventory->lookups,
            'callbacks' => (object) $inventory->callbacks];
        echo canonical($mode === 'symbols' ? $symbols : $result + ['symbols' => $symbols])."\n";
    } else {
        echo canonical($result)."\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}

<?php

declare(strict_types=1);

namespace EdufyTools;

use Opis\JsonSchema\Validator;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/** Static inspection only: checking contracts must never execute module source. */
function unavailableClass(string $file, string $class): ?Node\Stmt\ClassLike
{
    $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse((string) file_get_contents($file));
    $nodes = (new NodeTraverser(new NameResolver))->traverse($nodes ?? []);

    return (new NodeFinder)->findFirst($nodes, static fn (Node $n): bool => $n instanceof Node\Stmt\ClassLike
        && isset($n->namespacedName) && $n->namespacedName->toString() === $class);
}

/** Follow nominal class/interface ancestry without executing module code. */
function unavailableImplements(string $dir, array $psr4, string $class, string $port, array $seen = []): bool
{
    if (isset($seen[$class]) || ($file = moduleClassFile($dir, $psr4, $class)) === null) {
        return false;
    }
    $node = unavailableClass($file, $class);
    if ($seen === [] && ! $node instanceof Node\Stmt\Class_) {
        return false;
    }
    $seen[$class] = true;
    if ($node instanceof Node\Stmt\Interface_) {
        if ($class === $port) {
            return true;
        }
        $parents = $node->extends;
    } elseif ($node instanceof Node\Stmt\Class_) {
        $parents = $node->implements;
        if ($node->extends !== null) {
            $parents[] = $node->extends;
        }
    } else {
        return false;
    }
    foreach ($parents as $parent) {
        if (unavailableImplements($dir, $psr4, $parent->toString(), $port, $seen)) {
            return true;
        }
    }

    return false;
}

/** A refusal-only class cannot hide IO in its file scope or parameter defaults. */
function unavailableRefusalFile(string $file): bool
{
    $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse((string) file_get_contents($file));
    $safe = static function (array $nodes) use (&$safe): bool {
        foreach ($nodes as $node) {
            if ($node instanceof Node\Stmt\Namespace_) {
                if (! $safe($node->stmts)) {
                    return false;
                }
            } elseif ($node instanceof Node\Stmt\Declare_) {
                if ($node->stmts !== null || count($node->declares) !== 1 || $node->declares[0]->key->toString() !== 'strict_types'
                    || ! $node->declares[0]->value instanceof Node\Scalar\Int_ || $node->declares[0]->value->value !== 1) {
                    return false;
                }
            } elseif (! $node instanceof Node\Stmt\Use_ && ! $node instanceof Node\Stmt\GroupUse && ! $node instanceof Node\Stmt\Class_) {
                return false;
            }
        }

        return true;
    };

    return $safe($nodes ?? []) && count((new NodeFinder)->findInstanceOf($nodes ?? [], Node\Stmt\Class_::class)) === 1;
}

/** Include inherited declarations: Marketplace's CourseReader extends its local domain view. */
function unavailablePortMethods(string $dir, array $psr4, string $port, array $seen = []): array
{
    if (isset($seen[$port]) || ($file = moduleClassFile($dir, $psr4, $port)) === null) {
        throw new \RuntimeException('port must resolve to an interface through module PSR-4');
    }
    $seen[$port] = true;
    $node = unavailableClass($file, $port);
    if (! $node instanceof Node\Stmt\Interface_) {
        throw new \RuntimeException('port must resolve to an interface through module PSR-4');
    }
    $methods = array_map(static fn ($method): string => $method->name->toString(), $node->getMethods());
    foreach ($node->extends as $parent) {
        $methods = [...$methods, ...unavailablePortMethods($dir, $psr4, $parent->toString(), $seen)];
    }
    $methods = array_values(array_unique($methods));
    sort($methods, SORT_STRING);

    return $methods;
}

/** All approved bindings are unconditional register() calls, directly or through a local registration method. */
function unavailableBinding(Node\Stmt\Class_ $provider, array $entry): bool
{
    $seen = [];
    $found = [];
    $visit = static function (string $name) use (&$visit, &$seen, &$found, $provider, $entry): void {
        if (isset($seen[$name])) {
            return;
        }
        $seen[$name] = true;
        foreach ($provider->getMethod($name)?->stmts ?? [] as $statement) {
            if ($statement instanceof Node\Stmt\Return_ || ($statement instanceof Node\Stmt\Expression && $statement->expr instanceof Node\Expr\Throw_)) {
                break;
            }
            if (! $statement instanceof Node\Stmt\Expression || ! $statement->expr instanceof Node\Expr\MethodCall) {
                continue;
            }
            $call = $statement->expr;
            if (! $call->name instanceof Node\Identifier) {
                continue;
            }
            if ($call->var instanceof Node\Expr\Variable && $call->var->name === 'this') {
                $visit($call->name->toString());
            }
            if (! $call->var instanceof Node\Expr\PropertyFetch || ! $call->var->var instanceof Node\Expr\Variable
                || $call->var->var->name !== 'this' || ! $call->var->name instanceof Node\Identifier || $call->var->name->toString() !== 'app') {
                continue;
            }
            $args = $call->getArgs();
            $abstract = $args[0]->value ?? null;
            $concrete = $args[1]->value ?? null;
            if ($abstract instanceof Node\Expr\ClassConstFetch && $abstract->class instanceof Node\Name
                && $abstract->class->toString() === $entry['port']) {
                $found[] = $call->name->toString() === $entry['binding']['method']
                    && $abstract->name instanceof Node\Identifier && strtolower($abstract->name->toString()) === 'class'
                    && $concrete instanceof Node\Expr\ClassConstFetch && $concrete->class instanceof Node\Name
                    && $concrete->class->toString() === $entry['adapter']
                    && $concrete->name instanceof Node\Identifier && strtolower($concrete->name->toString()) === 'class';
            }
        }
    };
    $visit('register');

    // A later binding in boot(), a closure or a conditional is not an approved replacement.
    $all = (new NodeFinder)->find($provider->stmts, static fn (Node $n): bool => $n instanceof Node\Expr\MethodCall
        && in_array($n->name instanceof Node\Identifier ? $n->name->toString() : '', ['bind', 'bindIf', 'singleton', 'scoped', 'instance'], true)
        && ($n->args[0]->value ?? null) instanceof Node\Expr\ClassConstFetch
        && $n->args[0]->value->class instanceof Node\Name && $n->args[0]->value->class->toString() === $entry['port']);

    return $found === [true] && count($all) === 1;
}

/** @return array<string, true> Validated files, exclusively the eight frozen D20 identities. */
function unavailableCapabilities(string $root, array $services, array $operationPorts, array $operationAdapters, callable $err): array
{
    $label = 'architecture/manifests/unavailable-capabilities.json';
    try {
        $instance = json_decode((string) file_get_contents($root.'/'.$label), false, 512, JSON_THROW_ON_ERROR);
        $schema = json_decode((string) file_get_contents($root.'/architecture/schemas/unavailable-capabilities.schema.json'), false, 512, JSON_THROW_ON_ERROR);
        if (! (new Validator)->validate($instance, $schema)->isValid()) {
            $err($label.': must contain exactly the eight approved D20 records (no unknown, duplicate or altered identities)');

            return [];
        }
        $entries = readJson($root.'/'.$label)['entries'];
    } catch (\Throwable $e) {
        $err($label.': cannot validate D20 registry: '.$e->getMessage());

        return [];
    }
    $files = [];
    foreach ($entries as $entry) {
        $name = $entry['adapter'];
        try {
            $service = $entry['consumer_service'];
            $module = $entry['consumer_module'];
            if (! isset($services[$service], $services[$entry['owner']]) || ! in_array($module, $services[$service]['modules'] ?? [], true)) {
                throw new \RuntimeException('consumer/module/owner must name existing services and the owning module');
            }
            $dir = $root.'/modules/'.$service.'/'.$module;
            $psr4 = readJson($dir.'/composer.json')['autoload']['psr-4'];
            $file = moduleClassFile($dir, $psr4, $name);
            if ($file === null || dirname($file) !== realpath($dir.'/src/Infrastructure/Unavailable')) {
                throw new \RuntimeException('adapter must resolve to its existing Unavailable file through module PSR-4');
            }
            if (isset($operationAdapters[$file])) {
                throw new \RuntimeException('D20 capability overlaps an existing operation adapter');
            }
            foreach ($operationPorts as $ports) {
                foreach (is_array($ports) ? $ports : [] as $port) {
                    if (is_array($port) && ($port['port'] ?? null) === $entry['port']) {
                        throw new \RuntimeException('D20 capability overlaps an existing operation port');
                    }
                }
            }
            $methods = $entry['methods'];
            sort($methods, SORT_STRING);
            if (unavailablePortMethods($dir, $psr4, $entry['port']) !== $methods) {
                throw new \RuntimeException('port methods differ from the approved methods');
            }
            $adapter = unavailableClass($file, $name);
            if (! $adapter instanceof Node\Stmt\Class_ || ! $adapter->isFinal() || $adapter->extends !== null
                || array_map(static fn ($n): string => $n->toString(), $adapter->implements) !== [$entry['port']]
                || count($adapter->stmts) !== count($methods)) {
                throw new \RuntimeException('adapter must implement the approved port with only refusal methods');
            }
            if (! unavailableRefusalFile($file)) {
                throw new \RuntimeException('must preserve refusal before IO at file scope');
            }
            foreach ($entry['refusals'] as $method => $refusal) {
                $node = $adapter->getMethod($method);
                $throw = $node?->stmts[0] ?? null;
                $expr = $throw instanceof Node\Stmt\Expression ? $throw->expr : null;
                $new = $expr instanceof Node\Expr\Throw_ ? $expr->expr : null;
                $arguments = $new instanceof Node\Expr\New_ ? array_map(static fn ($a) => $a->value instanceof Node\Scalar\String_ ? $a->value->value : null, $new->args) : [];
                foreach ($node?->params ?? [] as $parameter) {
                    if ($parameter->default !== null && ! $parameter->default instanceof Node\Scalar
                        && ! ($parameter->default instanceof Node\Expr\ConstFetch && in_array(strtolower($parameter->default->name->toString()), ['null', 'true', 'false'], true))) {
                        throw new \RuntimeException($method.': must preserve refusal before IO in parameter defaults');
                    }
                }
                if ($node === null || ! $node->isPublic() || $node->isStatic() || count($node->stmts ?? []) !== 1
                    || ! $new instanceof Node\Expr\New_ || ! $new->class instanceof Node\Name
                    || $new->class->toString() !== 'Edufy\\Runtime\\CapabilityUnavailable'
                    || $arguments !== [$refusal['operation'], $entry['owner'], $refusal['reason']]) {
                    throw new \RuntimeException($method.': must preserve approved CapabilityUnavailable refusal before IO');
                }
            }
            $providerFile = moduleClassFile($dir, $psr4, $entry['binding']['provider']);
            $provider = $providerFile === null ? null : unavailableClass($providerFile, $entry['binding']['provider']);
            $bindingTarget = $provider;
            if ($provider instanceof Node\Stmt\Class_ && ! unavailableBinding($provider, $entry) && $provider->extends instanceof Node\Name) {
                $parentFqcn = $provider->extends->toString();
                $parentFile = moduleClassFile($dir, $psr4, $parentFqcn);
                $parent = $parentFile === null ? null : unavailableClass($parentFile, $parentFqcn);
                if ($parent instanceof Node\Stmt\Class_) {
                    $bindingTarget = $parent;
                }
            }
            $registered = readJson($dir.'/composer.json')['extra']['laravel']['providers'] ?? [];
            if (! in_array($entry['binding']['provider'], $registered, true) || ! $bindingTarget instanceof Node\Stmt\Class_ || ! unavailableBinding($bindingTarget, $entry)) {
                throw new \RuntimeException('active provider binding differs from the approved port/adapter binding');
            }
            $files[$file] = true;
        } catch (\Throwable $e) {
            $err($label.' '.$name.': '.$e->getMessage());
        }
    }

    return $files;
}

/** Resolve without loading module code or its runtime dependencies. */
function moduleClassFile(string $moduleDir, array $psr4, string $class): ?string
{
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $class) !== 1) {
        return null;
    }
    // Composer tries the most specific prefix first, then every directory and shorter matching prefix.
    uksort($psr4, static fn (string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));
    foreach ($psr4 as $prefix => $directories) {
        if (! str_starts_with($class, $prefix)) {
            continue;
        }
        foreach ((array) $directories as $directory) {
            if (! is_string($directory)) {
                continue;
            }
            $file = $moduleDir.'/'.trim($directory, '/').'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                return realpath($file) ?: $file;
            }
        }
    }

    return null;
}

/** @return list<string>|null Declared methods, or null when the PSR-4 class is not an interface. */
function portInterfaceMethods(string $file, string $class): ?array
{
    $tokens = array_values(array_filter(token_get_all((string) file_get_contents($file)),
        static fn ($token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    $namespace = '';
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (is_array($token) && $token[0] === T_NAMESPACE) {
            $namespace = '';
            while (++$i < $count && $tokens[$i] !== ';' && $tokens[$i] !== '{') {
                $namespace .= is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            }
        } elseif (is_array($token) && $token[0] === T_INTERFACE
            && ($tokens[$i + 1][0] ?? null) === T_STRING
            && ltrim($namespace.'\\'.$tokens[$i + 1][1], '\\') === $class) {
            while (++$i < $count && $tokens[$i] !== '{') {
                // Skip the name and any parent interfaces; inherited methods are not declarations here.
            }
            $depth = 0;
            $methods = [];
            for (; $i < $count; $i++) {
                $token = $tokens[$i];
                if ($token === '{') {
                    $depth++;
                } elseif ($token === '}' && --$depth === 0) {
                    return $methods;
                } elseif ($depth === 1 && is_array($token) && $token[0] === T_FUNCTION) {
                    $next = $i + 1;
                    if (($tokens[$next][1] ?? $tokens[$next] ?? null) === '&') {
                        $next++;
                    }
                    if (($tokens[$next][0] ?? null) === T_STRING) {
                        $methods[] = $tokens[$next][1];
                    }
                }
            }
        }
    }

    return null;
}

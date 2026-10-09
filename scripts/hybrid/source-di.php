<?php
declare(strict_types=1);

/** Pure AST companion; no product autoload, Reflection or source execution. */
final class SourceDI extends PhpParser\NodeVisitorAbstract
{
    public array $members = [];
    public array $registrations = [];
    public array $attributes = [];
    public array $methods = [];
    public array $origins = [];
    public array $properties = [];
    public array $functions = [];
    public array $branches = [];
    public array $operands = [];
    public array $runs = [];
    public array $assignments = [];
    public array $propertyMaps = [];
    public array $closures = [];
    private array $stack = [];
    private array $symbols = [];
    private array $classes = [];

    public function __construct(private string $path, private string $sha256, private string $bytes, private bool $bodyMetadata = true) {}

    public static function fingerprint(mixed $value): mixed
    {
        if ($value instanceof PhpParser\Node) {
            $result = ['node' => $value->getType()];
            foreach ($value->getSubNodeNames() as $key) { $result[$key] = self::fingerprint($value->$key); }
            if ($value instanceof PhpParser\Node\Name) {
                $result['resolved'] = (string) ($value->getAttribute('resolvedName') ?? $value);
            }
            return $result;
        }
        if (is_float($value)) { return ['float_hex' => bin2hex(pack('E', $value))]; }
        return is_array($value) ? array_map(self::fingerprint(...), $value) : $value;
    }

    private function span(PhpParser\Node $node): array { return [$node->getStartFilePos(), $node->getEndFilePos() + 1]; }
    private function symbol(): string { return $this->symbols ? end($this->symbols) : '<file>'; }
    private function lexical(): string { foreach (array_reverse($this->symbols) as $symbol) { if (!str_starts_with($symbol, 'closure@')) { return $symbol; } } return '<file>'; }
    private function name(mixed $node): ?string
    {
        if (!$node instanceof PhpParser\Node\Name) { return null; }
        $literal = strtolower((string) $node);
        if (in_array($literal, ['self', 'parent', 'static'], true)) {
            $class = $this->classes ? end($this->classes) : [];
            return $class[$literal] ?? null;
        }
        return (string) ($node->getAttribute('resolvedName') ?? $node);
    }
    private function value(mixed $node): ?string
    {
        if ($node instanceof PhpParser\Node\Scalar\String_ && preg_match('//u', $node->value) === 1) { return ltrim($node->value, '\\'); }
        if ($node instanceof PhpParser\Node\Expr\ClassConstFetch && strtolower((string) $node->name) === 'class') { return $this->name($node->class); }
        return null;
    }
    private function argument(PhpParser\Node $call, string $name, int $ordinal): mixed
    {
        foreach ($call->args as $argument) {
            if ($argument instanceof PhpParser\Node\Arg && $argument->name !== null && (string) $argument->name === $name) { return $argument->value; }
        }
        $argument = $call->args[$ordinal] ?? null;
        return $argument instanceof PhpParser\Node\Arg && $argument->name === null && !$argument->unpack ? $argument->value : null;
    }
    private function receiver(mixed $node): ?string
    {
        if ($node instanceof PhpParser\Node\Expr\Variable && is_string($node->name)) { return '$'.$node->name; }
        if ($node instanceof PhpParser\Node\Expr\PropertyFetch && $node->name instanceof PhpParser\Node\Identifier) {
            $base = $this->receiver($node->var);
            return $base === null ? null : $base.'->'.$node->name;
        }
        return null;
    }
    /** PHP callable tuples are indexed by logical keys, not source order. */
    private function callableTuple(PhpParser\Node\Expr\Array_ $node): ?array
    {
        if (count($node->items) !== 2) { return null; }
        $values = []; $next = 0;
        foreach ($node->items as $item) {
            if ($item === null || $item->unpack) { return null; }
            if ($item->key === null) { $key = $next; }
            elseif ($item->key instanceof PhpParser\Node\Scalar\Int_) { $key = $item->key->value; }
            elseif ($item->key instanceof PhpParser\Node\Scalar\String_ && in_array($item->key->value, ['0', '1'], true)) { $key = (int) $item->key->value; }
            else { return null; }
            if (!in_array($key, [0, 1], true) || isset($values[$key])) { return null; }
            $values[$key] = $item->value; $next = max($next, $key + 1);
        }
        return isset($values[0], $values[1]) ? [$values[0], $values[1]] : null;
    }
    /** Inventory every finite value branch; false requires an invocation denial. */
    private function callableTarget(PhpParser\Node $node): bool
    {
        if ($node instanceof PhpParser\Node\Expr\BinaryOp\Coalesce) {
            $left = $this->callableTarget($node->left); $right = $this->callableTarget($node->right);
            return $left && $right;
        }
        if ($node instanceof PhpParser\Node\Expr\Ternary) {
            $yes = $this->callableTarget($node->if ?? $node->cond); $no = $this->callableTarget($node->else);
            return $yes && $no;
        }
        if ($node instanceof PhpParser\Node\Expr\Array_) {
            $tuple = $this->callableTuple($node);
            $class = $tuple === null ? null : $this->value($tuple[0]);
            if ($class === null || !$tuple[1] instanceof PhpParser\Node\Scalar\String_) { return false; }
            $this->member($node, 'static_callable', $class, $tuple[1]->value);
            return true;
        }
        if ($node instanceof PhpParser\Node\Scalar\String_ && preg_match('/^([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::([A-Za-z_][A-Za-z0-9_]*)$/', $node->value, $match)) {
            $this->member($node, 'static_callable', ltrim($match[1], '\\'), $match[2]);
            return true;
        }
        // The ordinary StaticCall visitor inventories this first-class literal.
        return $node instanceof PhpParser\Node\Expr\StaticCall && $node->isFirstClassCallable()
            && $this->name($node->class) !== null && $node->name instanceof PhpParser\Node\Identifier;
    }
    /** Literal syntax is a callback only at executable/escaping use sites.
     * Comparisons and foreach inputs are proven data. Ambiguous class-evidenced
     * escapes remain protected; unresolved dispatchers have a separate closed denial.
     */
    private function callableUse(PhpParser\Node $node, bool $classEvidence): bool
    {
        $parent = $this->stack ? end($this->stack) : null;
        // Direct executable targets (including value selectors) have already
        // been classified by the owning FuncCall before this data-use check.
        if ($parent instanceof PhpParser\Node\Expr\BinaryOp
            || $parent instanceof PhpParser\Node\Stmt\Foreach_ && $parent->expr === $node) { return false; }
        if ($parent instanceof PhpParser\Node\Expr\FuncCall && $parent->name === $node) { return true; }
        if ($parent instanceof PhpParser\Node\Arg) {
            $call = count($this->stack) > 1 ? $this->stack[count($this->stack) - 2] : null;
            if ($call instanceof PhpParser\Node\Expr\FuncCall) {
                $dispatcher = SourceSymbols::callbackDispatcher($call);
                if ($dispatcher !== null && ($call->args[0] ?? null) === $parent) { return true; }
                // PHP's callback-taking builtins have finite argument positions.
                $name = $call->name instanceof PhpParser\Node\Name ? strtolower((string) $call->name) : '';
                $positions = ['array_map' => [0], 'array_filter' => [1], 'array_walk' => [1],
                    'array_walk_recursive' => [1], 'usort' => [1], 'uasort' => [1], 'uksort' => [1],
                    'preg_replace_callback' => [1], 'register_shutdown_function' => [0],
                    'set_error_handler' => [0], 'set_exception_handler' => [0]];
                if (isset($positions[$name]) && ($parent->name !== null ? strtolower((string) $parent->name) === 'callback'
                    : in_array(array_search($parent, $call->args, true), $positions[$name], true))) { return true; }
            }
            // Container invocation is an explicit callable sink; other method
            // arguments are data here and remain subject to ordinary source proof.
            return ($node instanceof PhpParser\Node\Expr\Array_ && $classEvidence)
                || ($call instanceof PhpParser\Node\Expr\MethodCall || $call instanceof PhpParser\Node\Expr\NullsafeMethodCall)
                && $call->name instanceof PhpParser\Node\Identifier && strtolower((string) $call->name) === 'call'
                && ($parent->name !== null ? strtolower((string) $parent->name) === 'callback' : ($call->args[0] ?? null) === $parent);
        }
        // A class literal/member identity escaping through return/assignment
        // remains a potential callable; scalar two-element data has no such proof.
        return $classEvidence && ($parent instanceof PhpParser\Node\Stmt\Return_
            || $parent instanceof PhpParser\Node\Expr\ArrowFunction
            || $parent instanceof PhpParser\Node\Expr\Assign
            || $parent instanceof PhpParser\Node\Expr\AssignRef);
    }
    public function descriptor(PhpParser\Node $node, ?string $symbol = null): array
    {
        return ['path' => $this->path, 'sha256' => $this->sha256, 'symbol' => $symbol ?? $this->symbol(), 'byte_span' => $this->span($node)];
    }
    private function parameters(array $params): array
    {
        return array_map(static fn ($param, $ordinal): array => [
            'name' => is_string($param->var->name) ? $param->var->name : null, 'ordinal' => $ordinal,
            'type' => self::fingerprint($param->type), 'default' => self::fingerprint($param->default),
            'variadic' => $param->variadic, 'by_reference' => $param->byRef,
            'attributes' => self::fingerprint($param->attrGroups),
        ], $params, array_keys($params));
    }
    private function closure(PhpParser\Node $node): array
    {
        $captures = [];
        if ($node instanceof PhpParser\Node\Expr\Closure) {
            foreach ($node->uses as $use) { $captures[] = ['name' => $use->var->name, 'by_reference' => $use->byRef]; }
        } else {
            $parameters = array_column($this->parameters($node->params), 'name');
            foreach ((new PhpParser\NodeFinder())->findInstanceOf($node->expr, PhpParser\Node\Expr\Variable::class) as $variable) {
                if (is_string($variable->name) && !in_array($variable->name, [...$parameters, 'this'], true)) {
                    $captures[$variable->name] = ['name' => $variable->name, 'by_reference' => false];
                }
            }
            ksort($captures); $captures = array_values($captures);
        }
        return ['byte_span' => $this->span($node), 'start_line' => $node->getStartLine(), 'end_line' => $node->getEndLine(),
            'ast_sha256' => hash('sha256', canonical(self::fingerprint($node))),
            'parameters' => $this->parameters($node->params), 'captures' => $captures, 'enclosing_symbol' => $this->lexical()];
    }
    private function member(PhpParser\Node $node, string $dispatch, ?string $class, ?string $member): void
    {
        $row = ['path' => $this->path, 'sha256' => $this->sha256, 'call_span' => $this->span($node),
            'enclosing_symbol' => $this->symbol(), 'dispatch' => $dispatch, 'static_class' => $class, 'member' => $member, 'site_ids' => []];
        $parent = $this->stack ? end($this->stack) : $node;
        $instanceScope = false;
        foreach (array_reverse($this->stack) as $ancestor) {
            if (($ancestor instanceof PhpParser\Node\Expr\Closure || $ancestor instanceof PhpParser\Node\Expr\ArrowFunction) && $ancestor->static) { break; }
            if ($ancestor instanceof PhpParser\Node\Stmt\ClassMethod) { $instanceScope = !$ancestor->isStatic(); break; }
            if ($ancestor instanceof PhpParser\Node\Stmt\ClassLike || $ancestor instanceof PhpParser\Node\Stmt\Function_) { break; }
        }
        $this->operands[$this->path.':'.implode(':', $row['call_span'])] = [
            'parent' => $this->descriptor($parent), 'lexical' => $this->lexical(),
            'instance_scope' => $instanceScope, 'language_class' => $node instanceof PhpParser\Node\Expr\StaticCall && $node->class instanceof PhpParser\Node\Name && $node->name instanceof PhpParser\Node\Identifier && in_array(strtolower($node->class->toString()), ['self', 'parent', 'static'], true) ? strtolower($node->class->toString()) : null, 'ast' => $this->bodyMetadata ? self::fingerprint($node) : null];
        $this->members[] = $row;
    }
    public function enterNode(PhpParser\Node $node)
    {
        if ($node instanceof PhpParser\Node\Stmt\ClassLike) {
            $this->classes[] = ['self' => isset($node->namespacedName) && !$node instanceof PhpParser\Node\Stmt\Trait_ ? (string) $node->namespacedName : null,
                'parent' => $node instanceof PhpParser\Node\Stmt\Class_ && $node->extends !== null ? $this->name($node->extends) : null];
            $this->symbols[] = isset($node->namespacedName) ? (string) $node->namespacedName : '<anonymous@'.$node->getStartFilePos().'>';
        } elseif ($node instanceof PhpParser\Node\Stmt\Function_) {
            $this->symbols[] = (string) $node->namespacedName;
            $this->functions[$this->symbol()] = $this->descriptor($node);
        } elseif ($node instanceof PhpParser\Node\Stmt\ClassMethod) {
            $this->symbols[] = $this->symbol().'::'.$node->name;
            $this->methods[$this->symbol()] = ['descriptor' => $this->descriptor($node), 'public' => $node->isPublic(),
                'static' => $node->isStatic(), 'private' => $node->isPrivate(), 'abstract' => $node->isAbstract(), 'parameters' => $this->parameters($node->params),
                'start_line' => $node->getStartLine(), 'end_line' => $node->getEndLine(),
                'body_ast' => $this->bodyMetadata ? self::fingerprint($node->stmts) : null, 'return_type' => self::fingerprint($node->returnType)];
        }
        if ($node instanceof PhpParser\Node\Expr\Assign
            && $node->var instanceof PhpParser\Node\Expr\ArrayDimFetch
            && $this->receiver($node->var->var) === '$this' && $this->value($node->var->dim) === 'env') {
            $this->assignments[] = $this->descriptor($node, $this->lexical());
        }
        if ($node instanceof PhpParser\Node\Stmt\Property) {
            foreach ($node->props as $property) {
                $this->properties[$this->symbol().'::$'.$property->name] = $this->descriptor($node, $this->symbol().'::$'.$property->name);
                if (in_array((string) $property->name, ['bindings', 'singletons', 'commands', 'devCommands'], true) && ($node->isPublic() || in_array((string) $property->name, ['commands', 'devCommands'], true))
                    && $property->default instanceof PhpParser\Node\Expr\Array_) {
                    $items = []; $literal = true;
                    foreach ($property->default->items as $item) {
                        if ($item === null || $item->unpack || ($value = $this->value($item->value)) === null) { $literal = false; break; }
                        $key = $item->key === null || $item->key instanceof PhpParser\Node\Scalar\Int_ ? $value : $this->value($item->key);
                        if ($key === null || isset($items[$key])) { $literal = false; break; }
                        $items[$key] = $value;
                    }
                    if ($literal) { $this->propertyMaps[$this->symbol().'::$'.$property->name] = [
                        'descriptor' => $this->properties[$this->symbol().'::$'.$property->name], 'items' => $items]; }
                }

            }
        }
        // Record attribute ownership before descending into parameter/property groups.
        if (property_exists($node, 'attrGroups') && $node->attrGroups) {
            $scope = $node instanceof PhpParser\Node\Param ? 'parameter' : ($node instanceof PhpParser\Node\Stmt\Property ? 'property' : ($node instanceof PhpParser\Node\Stmt\ClassLike ? 'class' : 'method'));
            $symbol = $this->symbol();
            if ($scope === 'property') { $symbol .= '::$'.$node->props[0]->name; }
            $ordinal = 0;
            foreach ($node->attrGroups as $group) { foreach ($group->attrs as $attribute) {
                $row = ['path' => $this->path, 'sha256' => $this->sha256, 'symbol' => $symbol, 'scope' => $scope,
                    'parameter' => $scope === 'parameter' ? $node->var->name : null, 'ordinal' => $ordinal++,
                    'identity' => $this->name($attribute->name), 'attribute_span' => $this->span($attribute)];
                $this->attributes[hash('sha256', canonical($row))] = $row;
            } }
        }
        if ($node instanceof PhpParser\Node\Expr\New_ && !$node->class instanceof PhpParser\Node\Stmt\Class_
            && (!$node->class instanceof PhpParser\Node\Name || strtolower((string) $node->class) === 'static')) {
            $this->member($node, 'dynamic_static', $this->name($node->class), '__construct');
        }
        if ($node instanceof PhpParser\Node\Expr\StaticCall) {
            $class = $this->name($node->class);
            $member = $node->name instanceof PhpParser\Node\Identifier ? (string) $node->name : null;
            $this->member($node, $class === null || $member === null ? 'dynamic_static' : ($node->isFirstClassCallable() ? 'static_callable' : 'static_call'), $class, $member);
        }
        if ($node instanceof PhpParser\Node\Expr\FuncCall && !$node->name instanceof PhpParser\Node\Name
            && !$this->callableTarget($node->name)) {
            $this->member($node, 'dynamic_static', null, null);
        }
        if (($node instanceof PhpParser\Node\Expr\StaticPropertyFetch || $node instanceof PhpParser\Node\Expr\ClassConstFetch)
            && !($node instanceof PhpParser\Node\Expr\ClassConstFetch && $node->name instanceof PhpParser\Node\Identifier && strtolower((string) $node->name) === 'class') && ($this->name($node->class) === null || !$node->name instanceof PhpParser\Node\Identifier && !$node->name instanceof PhpParser\Node\VarLikeIdentifier)) {
            $this->member($node, 'dynamic_static', $this->name($node->class), $node->name instanceof PhpParser\Node\Identifier || $node->name instanceof PhpParser\Node\VarLikeIdentifier ? (string) $node->name : null);
        }
        if (($node instanceof PhpParser\Node\Expr\StaticPropertyFetch || $node instanceof PhpParser\Node\Expr\ClassConstFetch)
            && $this->name($node->class) !== null
            && ($node->name instanceof PhpParser\Node\Identifier || $node->name instanceof PhpParser\Node\VarLikeIdentifier)
            && ($node instanceof PhpParser\Node\Expr\StaticPropertyFetch && in_array((string) $node->name, ['instance', 'alwaysUseConfig'], true))) {
            $this->member($node, 'static_value', $this->name($node->class), (string) $node->name);
        }
        if ($node instanceof PhpParser\Node\Expr\Array_ && ($tuple = $this->callableTuple($node)) !== null) {
            $class = $this->value($tuple[0]);
            $member = $tuple[1];
            if ($this->callableUse($node, $member instanceof PhpParser\Node\Scalar\String_
                && ($tuple[0] instanceof PhpParser\Node\Expr\ClassConstFetch
                    || $class !== null && str_contains($class, '\\'))
                || $tuple[0] instanceof PhpParser\Node\Expr\Variable)) {
                $this->member($node, 'static_callable', $class, $member instanceof PhpParser\Node\Scalar\String_ ? $member->value : null);
            }
        }
        if ($node instanceof PhpParser\Node\Scalar\String_ && $this->callableUse($node, true) && preg_match('/^([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::([A-Za-z_][A-Za-z0-9_]*)$/', $node->value, $match)) {
            $this->member($node, 'static_callable', ltrim($match[1], '\\'), $match[2]);
        }
        if ($node instanceof PhpParser\Node\Expr\FuncCall && $node->name instanceof PhpParser\Node\Name) {
            $dispatcher = SourceSymbols::callbackDispatcher($node);
            $callback = $node->args[0]->value ?? null;
            $literalStatic = $callback instanceof PhpParser\Node\Scalar\String_
                && preg_match('/^[A-Za-z_\\\\][A-Za-z0-9_\\\\]*::[A-Za-z_][A-Za-z0-9_]*$/', $callback->value);
            $tuple = $callback instanceof PhpParser\Node\Expr\Array_ ? $this->callableTuple($callback) : null;
            $literalArray = $tuple !== null && $this->value($tuple[0]) !== null
                && $tuple[1] instanceof PhpParser\Node\Scalar\String_;
            if (!$literalStatic && !$literalArray && (in_array($dispatcher, ['forward_static_call', 'forward_static_call_array'], true)
                || in_array($dispatcher, ['call_user_func', 'call_user_func_array'], true)
                && !$callback instanceof PhpParser\Node\Scalar\String_)) {
                $this->member($node, 'dynamic_static', null, null);
            }
        }
        if ($node instanceof PhpParser\Node\Expr\MethodCall || $node instanceof PhpParser\Node\Expr\NullsafeMethodCall) {
            $member = $node->name instanceof PhpParser\Node\Identifier ? (string) $node->name : null;
            $identity = $member === null ? null : strtolower($member);
            if ($identity === 'run') { $this->runs[] = $this->descriptor($node, $this->lexical()); }
            $apis = array_map('strtolower', ['bind', 'singleton', 'scoped', 'registerContextual', 'when', 'needs', 'give', 'giveTagged', 'giveConfig', 'addContextualBinding', 'whenHasAttribute', 'afterResolvingAttribute', 'resolveFromAttribute', 'build', 'resolve', 'make', 'makeWith', 'get', 'call', 'getClosure', 'extend', 'bindIf', 'singletonIf', 'scopedIf', 'instance', 'alias', 'offsetSet', 'offsetUnset', 'flush', 'bindMethod', 'getContextualConcrete', 'findInContextualBindings', 'hasMethodBinding', 'callMethodBinding', 'detectEnvironment', 'resolveEnvironmentUsing', 'currentEnvironmentIs', 'rebinding', 'beforeResolving', 'resolving', 'afterResolving', 'booting', 'booted', 'registered', 'setQueueResolver', 'setTransactionManagerResolver']);
            if (in_array($identity, ['invoke', 'invokeargs', 'newinstance', 'newinstanceargs', 'newinstancewithoutconstructor', 'setvalue'], true) || $identity === 'getclosure' && !in_array($this->receiver($node->var), ['$this'], true)) {
                $target = $node->var instanceof PhpParser\Node\Expr\New_ ? $this->name($node->var->class) : null;
                $this->member($node, 'reflection_execution', $target, $member);
            }
            if ($node->isFirstClassCallable()) { $this->member($node, 'static_callable', null, $member); }
            if ($member === null || in_array($identity, $apis, true)) { $this->member($node, 'instance_di', null, $member); }
            if (in_array($identity, ['bind', 'singleton', 'scoped', 'registercontextual', 'extend', 'alias'], true)) {
                $api = $identity === 'registercontextual' ? 'registerContextual' : $identity;
                $abstract = $this->value($this->argument($node, $api === 'registerContextual' ? 'id' : 'abstract', 0));
                $concrete = $this->argument($node, $api === 'alias' ? 'alias' : 'concrete', 1);
                $isClosure = $concrete instanceof PhpParser\Node\Expr\Closure || $concrete instanceof PhpParser\Node\Expr\ArrowFunction;
                $row = ['path' => $this->path, 'sha256' => $this->sha256, 'call_span' => $this->span($node), 'enclosing_symbol' => $api === 'registerContextual' ? $this->symbol() : $this->lexical(),
                    'api' => $api, 'receiver' => $this->receiver($node->var), 'record_id' => $api === 'registerContextual' ? $abstract : null,
                    'abstract' => $api === 'registerContextual' ? null : $abstract,
                    'concrete_kind' => $api === 'registerContextual' ? null : ($isClosure ? 'closure' : ($this->value($concrete) !== null || $concrete === null && $abstract !== null ? 'class' : null)),
                    'concrete' => $api === 'registerContextual' || $isClosure ? null : ($this->value($concrete) ?? ($concrete === null ? $abstract : null)),
                    'closure_witness' => $isClosure ? $this->closure($concrete) : null, 'relay_sites' => []];
                $this->registrations[hash('sha256', canonical($row))] = $row;
                // Finite literal foreach key/value pairs keep each original Closure
                // witness while committing its distinct scalar capture.
                foreach (array_reverse($this->stack) as $loop) {
                    if (!$loop instanceof PhpParser\Node\Stmt\Foreach_ || !$loop->expr instanceof PhpParser\Node\Expr\Array_
                        || !$loop->keyVar instanceof PhpParser\Node\Expr\Variable || !$loop->valueVar instanceof PhpParser\Node\Expr\Variable
                        || !($node->args[0]->value ?? null) instanceof PhpParser\Node\Expr\Variable
                        || $node->args[0]->value->name !== $loop->keyVar->name || !$isClosure
                        || !in_array($loop->valueVar->name, array_column($row['closure_witness']['captures'], 'name'), true)) { continue; }
                    $expanded = [];
                    foreach ($loop->expr->items as $item) {
                        if ($item === null || $item->unpack || ($key = $this->value($item->key)) === null || ($value = $this->value($item->value)) === null) { $expanded = []; break; }
                        $finite = array_replace($row, ['abstract' => $key, 'concrete' => $value,
                            'relay_sites' => [$this->descriptor($item, $this->lexical())]]);
                        $expanded[hash('sha256', canonical($finite))] = $finite;
                    }
                    $this->registrations += $expanded;
                    break;
                }

                if ($concrete instanceof PhpParser\Node\Expr\Ternary) {
                    $this->branches[] = ['registration' => $this->descriptor($node, $this->lexical()),
                        'condition_ast' => self::fingerprint($concrete->cond),
                        'yes_ast' => self::fingerprint($concrete->if), 'no_ast' => self::fingerprint($concrete->else),
                        'scalar_witness' => $concrete->else instanceof PhpParser\Node\Expr\ArrowFunction ? $this->closure($concrete->else) : null];
                }

            }
        }
        if (($node instanceof PhpParser\Node\Expr\MethodCall || $node instanceof PhpParser\Node\Expr\NullsafeMethodCall)
            && $node->name instanceof PhpParser\Node\Identifier) {
            $api = (string) $node->name;
            $positions = ['afterResolving' => 1, 'callAfterResolving' => 1, 'beforeResolving' => 1, 'resolving' => 1,
                'rebinding' => 1, 'booting' => 0, 'booted' => 0, 'registered' => 0,
                'extend' => 1, 'detectEnvironment' => 0, 'resolveEnvironmentUsing' => 0, 'initializeBuilder' => 1, 'setQueueResolver' => 0, 'setTransactionManagerResolver' => 0];
            if (isset($positions[$api])) {
                $callback = $this->argument($node, $api === 'initializeBuilder' ? 'configure' : (in_array($api, ['setQueueResolver', 'setTransactionManagerResolver'], true) ? 'resolver' : 'callback'), $positions[$api]);
                $literal = $callback instanceof PhpParser\Node\Expr\Closure || $callback instanceof PhpParser\Node\Expr\ArrowFunction;
                $this->origins[] = ['api' => $api === 'callAfterResolving' ? 'afterResolving' : $api, 'selector' => $positions[$api] === 1 && $api !== 'initializeBuilder' ? $this->value($this->argument($node, $api === 'callAfterResolving' ? 'name' : 'abstract', 0)) : null,
                    'registration' => $this->descriptor($node, $this->lexical()),
                    'callback' => $literal ? $this->descriptor($callback, $this->lexical()) : null,
                    'witness' => $literal ? $this->closure($callback) : null];
            }
        }
        if ($node instanceof PhpParser\Node\Expr\Closure || $node instanceof PhpParser\Node\Expr\ArrowFunction) {
            $this->closures[] = $this->descriptor($node, $this->lexical());
            $this->symbols[] = 'closure@'.$node->getStartLine();
        }
        $this->stack[] = $node;
        return null;
    }
    public function leaveNode(PhpParser\Node $node)
    {
        array_pop($this->stack);
        if ($node instanceof PhpParser\Node\Stmt\ClassLike) { array_pop($this->classes); }
        if ($node instanceof PhpParser\Node\Stmt\ClassLike || $node instanceof PhpParser\Node\Stmt\Function_
            || $node instanceof PhpParser\Node\Stmt\ClassMethod || $node instanceof PhpParser\Node\Expr\Closure
            || $node instanceof PhpParser\Node\Expr\ArrowFunction) { array_pop($this->symbols); }
        return null;
    }
    /** Fresh relations describe provenance. Consumers separately enforce guards and policy. */
    public static function relations(array $di, array $metadata, array $methods, array $recipes): array
    {
        $app = 'App\\Runtime\\RuntimeApplication::';
        $container = 'Illuminate\\Container\\Container::';
        $foundation = 'Illuminate\\Foundation\\Application::';
        $method = static function (string $symbol) use ($methods): ?array {
            foreach ($methods as $name => $value) { if (strtolower($name) === strtolower($symbol)) { return $value['descriptor']; } }
            return null;
        };
        $guards = [];
        foreach ($methods as $name => $value) {
            if (in_array($name, [$app.'assertDIIntegrity', $app.'assertHelperReady', $app.'build', $app.'call', $app.'resolve', 'App\\Runtime\\BindingAdmission::claimBuild', 'App\\Runtime\\BindingAdmission::checkTables', 'App\\Runtime\\SourceDIAdmission::origin', 'App\\Runtime\\CallbackAdmission::check', 'App\\Runtime\\LoadRuntimeConfiguration::bootstrap'], true)) { $guards[] = $value['descriptor']; }
        }
        $origins = [];
        foreach ($metadata['di_origins'] as $origin) {
            $symbol = $origin['registration']['symbol']; $api = $origin['api'];
            $provider = null; $recipe = null; $phase = null; $storage = match ($api) { 'rebinding' => 'reboundCallbacks', 'extend' => 'extenders', default => $api.'Callbacks' };
            if ($api === 'initializeBuilder' && $symbol === '<file>' && $origin['registration']['path'] === 'bootstrap/app.php') { $phase = 'builder_init'; $storage = null; }
            elseif ($symbol === $app.'__construct' && in_array($api, ['beforeResolving', 'afterResolving'], true)) { $phase = 'runtime_init'; }
            elseif ($symbol === 'Illuminate\\Events\\EventServiceProvider::register' && in_array($api, ['setQueueResolver', 'setTransactionManagerResolver'], true)) {
                $phase = 'active_factory'; $provider = 'framework.provider.Events.EventServiceProvider'; $recipe = 'di.base.recipe.03';
                $storage = $api === 'setQueueResolver' ? 'queueResolver' : 'transactionManagerResolver';
            }
            elseif ($symbol === 'Illuminate\\Log\\Context\\ContextServiceProvider::register' && $api === 'resolving') {
                $phase = 'register'; $provider = 'framework.provider.Log.Context.ContextServiceProvider';
            } elseif ($symbol === 'Illuminate\\Routing\\RoutingServiceProvider::registerUrlGenerator') {
                $provider = 'framework.provider.Routing.RoutingServiceProvider';
                if ($api === 'extend') { $phase = 'register'; $storage = 'extenders'; }
                elseif ($api === 'rebinding') { $phase = $origin['selector'] === 'request' ? 'active_factory' : 'active_extender'; $recipe = $phase === 'active_factory' ? 'di.base.recipe.08' : null; $storage = 'reboundCallbacks'; }
            } elseif ($symbol === $foundation.'registerDeferredProvider' && $api === 'booting') { $phase = 'deferred_registration'; }
            elseif ($symbol === 'Illuminate\\Foundation\\Bootstrap\\LoadConfiguration::bootstrap' && in_array($api, ['detectEnvironment', 'resolveEnvironmentUsing'], true)) {
                $phase = 'configuration_bootstrap'; $recipe = 'di.base.recipe.17'; $storage = $api === 'resolveEnvironmentUsing' ? 'environmentResolver' : null;
            }
            if ($phase === null && str_starts_with($symbol, 'Illuminate\\Foundation\\Configuration\\ApplicationBuilder::')) {
                $phase = 'builder_init';
            }
            if ($phase === null) {
                foreach ($metadata['records'] ?? [] as $record) {
                    if ($record['kind'] === 'provider' && $record['source']['path'] === $origin['registration']['path']
                        && str_starts_with($symbol, $record['target'].'::') && $origin['witness'] !== null) {
                        $provider = $record['id']; $phase = str_ends_with($symbol, '::boot') ? 'boot' : 'register'; break;
                    }
                }
            }
            if ($phase === null) { continue; }
            if ($provider !== null && in_array($phase, ['register', 'boot'], true)) {
                foreach ($metadata['di_origins'] as $outer) {
                    if ($outer['callback'] !== null && $outer['registration']['path'] === $origin['registration']['path']
                        && $outer['callback']['byte_span'][0] <= $origin['registration']['byte_span'][0]
                        && $origin['registration']['byte_span'][1] <= $outer['callback']['byte_span'][1]) { $phase = 'callback'; break; }
                }
            }
            $origins[] = $origin + ['provider_record' => $provider, 'recipe_id' => $recipe, 'record_id' => null,
                'registration_phase' => $phase, 'value_kind' => $origin['witness'] === null ? 'application_bound_method' : 'literal_closure', 'storage' => $storage];
        }
        // One lexical queue origin represents eight separate runtime identities.
        // Literal selectors and foreach keys are retained as separate envelopes.
        foreach ($origins as $i => $origin) {
            if ($origin['registration']['symbol'] === $app.'__construct' && $origin['api'] === 'beforeResolving' && $origin['selector'] === null) {
                unset($origins[$i]);
                foreach (['queue', 'queue.worker', 'queue.listener', 'queue.connection', 'Illuminate\\Queue\\QueueManager', 'Illuminate\\Queue\\Worker', 'Illuminate\\Queue\\Listener', 'Illuminate\\Queue\\SyncQueue'] as $selector) { $origins[] = array_replace($origin, ['selector' => $selector]); }
            }
        }
        $origins = array_values($origins);
        $scalar = null;
        foreach ($metadata['di_branches'] as $branch) {
            if ($branch['registration']['symbol'] === $container.'offsetSet' && $branch['scalar_witness'] !== null) {
                $scalar = $branch;
                $witness = $branch['scalar_witness'];
                $origins[] = ['api' => 'bind', 'selector' => 'env', 'registration' => $branch['registration'],
                    'callback' => array_replace($branch['registration'], ['byte_span' => $witness['byte_span']]),
                    'witness' => $witness, 'provider_record' => null, 'recipe_id' => 'di.base.recipe.17', 'record_id' => null,
                    'registration_phase' => 'configuration_bootstrap', 'value_kind' => 'source_value_closure', 'storage' => 'environment_value_binding'];
            }
        }
        $helperCallers = [];
        foreach ($recipes as $recipe) {
            if ($recipe['closure_witness'] !== null) {
                $helperCallers[] = ['path' => $recipe['source']['path'], 'sha256' => $recipe['source']['sha256'],
                    'symbol' => $recipe['enclosing_symbol'], 'byte_span' => $recipe['closure_witness']['byte_span']];
            }
        }
        foreach ($origins as $origin) { if ($origin['callback'] !== null) { $helperCallers[] = $origin['callback']; } }
        foreach ($metadata['di_closures'] as $closure) {
            if ($closure['symbol'] === 'App\\Runtime\\CallbackAdmission::sealDispatcher') { $helperCallers[] = $closure; }
        }
        $uniqueCallers = [];
        foreach ($helperCallers as $caller) { $uniqueCallers[canonical($caller)] = $caller; }
        $helperCallers = array_values($uniqueCallers);
        $bridgeIds = [];
        foreach ($di['guard_bridges'] as $id => $bridge) { $bridgeIds[$bridge['callee']['symbol']] = $id; }
        $result = [];
        foreach ($di['members'] as $id => $row) {
            $symbol = $row['enclosing_symbol']; $name = $row['member'];
            if (!in_array($row['dispatch'], ['dynamic_static', 'static_value', 'reflection_execution'], true)
                && !($row['dispatch'] === 'static_callable' && $row['static_class'] === null)
                && !($symbol === $container.'offsetSet' && $name === 'bind')
                && !($symbol === 'app' && strtolower($name ?? '') === 'getinstance')) { continue; }
            $facts = $metadata['di_operands'][$row['path'].':'.implode(':', $row['call_span'])] ?? null;
            if ($facts === null) { continue; }
            $operand = ['path' => $row['path'], 'sha256' => $row['sha256'], 'symbol' => $symbol, 'byte_span' => $row['call_span']];
            $entry = null; $mechanism = 'unavailable'; $contract = ['reason' => 'unknown_selected_route']; $selectedOrigins = [];
            $block = null;
            if ($symbol === $foundation.'configure') { $block = ['configure', 'configure_noninvoking']; }
            elseif ($symbol === $container.'getInstance' && $name === '__construct') { $block = ['getInstance', 'cold_global_noninvoking']; }
            elseif ($symbol === $container.'callMethodBinding') { $block = ['callMethodBinding', 'method_binding_noninvoking']; }
            elseif ($symbol === $container.'resolveFromAttribute') { $block = ['resolveFromAttribute', 'attribute_resolver_denied']; }
            elseif ($symbol === $container.'fireAfterResolvingAttributeCallbacks') { $block = ['fireAfterResolvingAttributeCallbacks', 'attribute_after_noninvoking']; }
            elseif ($symbol === $container.'resolveConcreteFromAttributes') { $block = ['resolveConcreteFromAttributes', 'conditional_attribute_noninvoking']; }
            elseif ($symbol === $container.'buildSelfBuildingInstance') { $block = ['build', 'selfbuilding_denied']; }
            elseif ($symbol === 'Illuminate\\Foundation\\Bootstrap\\LoadConfiguration::alwaysUse') { $block = ['alwaysUse', 'static_configuration_noninvoking']; }
            elseif ($symbol === $container.'extend') { $block = ['extend', 'resolved_extender_denied']; }
            if ($block !== null) {
                $entry = $method(($block[0] === 'alwaysUse' ? 'App\\Runtime\\LoadRuntimeConfiguration::' : $app).$block[0]); $mechanism = 'blocked_parent'; $contract = ['override' => $entry, 'reason' => $block[1]];
            } elseif (($symbol === $container.'build' || $facts['lexical'] === $container.'getClosure') && isset($bridgeIds[$container.'resolve'])) {
                $entry = $method($app.'build'); $mechanism = 'binding_factory';
                $contract = ['recipe_ids' => array_column($recipes, 'id'), 'source_record_ids' => array_values(array_unique(array_filter(array_column(array_filter($di['registrations'], static fn ($x) => in_array($x['api'], ['bind', 'singleton', 'scoped'], true)), 'record_id')))), 'bridge_id' => $bridgeIds[$container.'resolve'],
                    'source_value_origins' => array_column(array_values(array_filter($origins, static fn ($x) => $x['value_kind'] === 'source_value_closure')), 'registration')];
            } elseif ($symbol === $container.'currentEnvironmentIs' || $symbol === 'Illuminate\\Foundation\\EnvironmentDetector::detectWebEnvironment' || $symbol === 'Illuminate\\Foundation\\Bootstrap\\LoadConfiguration::bootstrap' && $name === 'environment') {
                $entry = $method($app.'currentEnvironmentIs'); $mechanism = 'environment_setup_invocation';
                $setup = $method('App\\Runtime\\LoadRuntimeConfiguration::bootstrap');
                $contract = ['setup' => $setup, 'detector' => $method($foundation.'detectEnvironment'), 'method' => $method($foundation.'environment'),
                    'scalar_binding_origin' => $scalar['registration'] ?? null];
                $selectedOrigins = array_values(array_filter($origins, static fn ($x) => in_array($x['api'], ['detectEnvironment', 'resolveEnvironmentUsing'], true)));
            } elseif ($symbol === $container.'offsetSet' && $scalar !== null) {
                $entry = $method($app.'offsetSet'); $mechanism = 'source_value_binding';
                $contract = ['abstract' => 'env', 'lifetime' => 'transient', 'assignment' => array_values(array_filter($metadata['di_assignments'], static fn ($x) => $x['symbol'] === $foundation.'detectEnvironment'))[0] ?? null,
                    'offset_registration' => $scalar['registration'], 'closure_witness' => $scalar['scalar_witness'],
                    'detector_origin' => $method('Illuminate\\Foundation\\Bootstrap\\LoadConfiguration::bootstrap'), 'build_bridge_id' => $bridgeIds[$container.'resolve'] ?? ''];
                $selectedOrigins = array_values(array_filter($origins, static fn ($x) => $x['value_kind'] === 'source_value_closure'));
            } elseif ($symbol === $foundation.'bootProvider') {
                $entry = $method($app.'bootProvider'); $mechanism = 'provider_boot';
                $contract = ['provider_record_ids' => array_values(array_unique(array_filter(array_column($recipes, 'provider'), static fn ($x) => str_starts_with($x, 'framework.provider.')))), 'method' => 'boot'];
            } elseif (in_array($symbol, [$container.'rebound', $container.'fireBeforeCallbackArray', $container.'fireCallbackArray', $foundation.'fireAppCallbacks', $foundation.'booted', $container.'resolve', $app.'initializeBuilder', 'Illuminate\\Support\\ServiceProvider::fireBootingCallbacks', 'Illuminate\\Support\\ServiceProvider::fireBootedCallbacks', 'Illuminate\\Events\\Dispatcher::resolveQueue', 'Illuminate\\Events\\Dispatcher::resolveTransactionManager', 'Illuminate\\Events\\Dispatcher::createQueuedHandlerCallable'], true)
                || str_starts_with($symbol, 'closure@') && in_array($facts['lexical'], [$app.'installCallback', $app.'extend', $app.'getExtenders', 'Illuminate\\Routing\\RoutingServiceProvider::registerUrlGenerator', 'App\\Runtime\\CallbackAdmission::sealDispatcher'], true)) {
                $entry = $method($app.'assertDIIntegrity'); $mechanism = 'callback_ledger';
                $contract = ['tables' => ['extenders', 'reboundCallbacks', 'beforeResolvingCallbacks', 'resolvingCallbacks', 'afterResolvingCallbacks', 'registeredCallbacks', 'bootingCallbacks', 'bootedCallbacks', 'queueResolver', 'transactionManagerResolver']];
                $selectedOrigins = array_values(array_filter($origins, static fn ($x) => !in_array($x['api'], ['bind', 'detectEnvironment', 'resolveEnvironmentUsing'], true)));
            } elseif ($facts['lexical'] === 'App\\Runtime\\ContextualAdmission::register') {
                $entry = $method($app.'registerContextual'); $mechanism = 'context_factory';
                $contract = ['record_ids' => array_values(array_unique(array_filter(array_column(array_filter($di['registrations'], static fn ($x) => $x['api'] === 'registerContextual'), 'record_id'))))];
            } elseif ($symbol === $container.'getClassForCallable' && isset($bridgeIds[$container.'call'])) {
                $entry = $method($app.'call'); $mechanism = 'callable_conversion'; $contract = ['parent_bridge_id' => $bridgeIds[$container.'call'], 'conversion' => 'first_class_callable'];
            } elseif ($symbol === 'App\\Runtime\\RegistrationScope::run') {
                $entry = $method($symbol); $mechanism = 'scope_writer'; $contract = ['writer_callsites' => array_values(array_filter($metadata['di_runs'], static fn ($x) => $x['path'] === 'app/Runtime/RuntimeApplication.php'))];
            } elseif ($symbol === 'app') {
                $entry = $method($app.'assertHelperReady'); $mechanism = 'global_warm_helper';
                $contract = ['helper' => $metadata['di_functions']['app'] ?? null, 'getter' => $method($container.'getInstance'),
                    'global_declaration' => $metadata['di_properties']['Illuminate\\Container\\Container::$instance'] ?? null,
                    'setter_origin' => $method($foundation.'registerBaseBindings'), 'guarded_callers' => [$entry, ...$helperCallers]];
            } elseif ($name === 'VERSION' && $symbol === $foundation.'version' || $name === 'instance' && in_array($symbol, [$container.'getInstance', $container.'setInstance', $app.'getInstance', $app.'assertHelperReady', $app.'assertDIIntegrity'], true)
                || $name === 'setInstance' && $symbol === $foundation.'registerBaseBindings') {
                $entry = $method($app.($symbol === $foundation.'registerBaseBindings' || $symbol === $container.'setInstance' ? 'setInstance' : 'getInstance'));
                $mechanism = 'late_static_value'; $contract = ['declaring_class' => $name === 'VERSION' ? 'Illuminate\\Foundation\\Application' : 'Illuminate\\Container\\Container', 'member' => $name,
                    'access' => $name === 'setInstance' ? 'method_call' : ($symbol === $container.'setInstance' ? 'write' : 'read')];
            } elseif ($name === 'alwaysUseConfig' && in_array($symbol, ['App\\Runtime\\LoadRuntimeConfiguration::bootstrap', 'Illuminate\\Foundation\\Bootstrap\\LoadConfiguration::bootstrap'], true)) {
                $entry = $method('App\\Runtime\\LoadRuntimeConfiguration::bootstrap'); $mechanism = 'blocked_parent';
                $contract = ['override' => $entry, 'reason' => 'static_configuration_noninvoking'];
            }
            if ($mechanism === 'unavailable' && $facts['language_class'] !== null
                && !preg_match('/^(App\\\\Runtime\\\\|Illuminate\\\\Container\\\\|Illuminate\\\\Foundation\\\\Application::|Illuminate\\\\Foundation\\\\Bootstrap\\\\LoadConfiguration::)/i', $facts['lexical'])) { continue; }
            $entry ??= $method($app.'assertDIIntegrity');
            if ($entry === null || in_array(null, $contract, true) || !$guards) { continue; }
            $relation = ['kind' => 'source_expression_relation', 'member_id' => $id, 'parent' => $facts['parent'], 'operand' => $operand,
                'ordinary_site_ids' => $row['site_ids'], 'entry' => $entry, 'callee' => $method($symbol) ?? $operand,
                'guard_descriptors' => $guards, 'scope' => ['runtime' => 'selected_runtime', 'process' => 'selected_process', 'application_class' => 'App\\Runtime\\RuntimeApplication'],
                'origins' => $selectedOrigins, 'mechanism' => $mechanism, 'contract' => $contract];
            $result[hash('sha256', canonical($relation))] = $relation;
        }
        return $result;
    }

    public function joinedMembers(array $sites): array
    {
        $members = [];
        foreach ($this->members as $row) {
            foreach ($sites as $id => $site) {
                if ($site['path'] === $row['path'] && $site['byte_span'][0] >= $row['call_span'][0] && $site['byte_span'][1] <= $row['call_span'][1]) { $row['site_ids'][] = $id; }
            }
            sort($row['site_ids'], SORT_STRING);
            $members[hash('sha256', canonical($row))] = $row;
        }
        return $members;
    }
}

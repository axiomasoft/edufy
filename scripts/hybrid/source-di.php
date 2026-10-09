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
    private array $stack = [];
    private array $symbols = [];
    private array $classes = [];

    public function __construct(private string $path, private string $sha256, private string $bytes) {}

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
                'static' => $node->isStatic(), 'parameters' => $this->parameters($node->params),
                'start_line' => $node->getStartLine(), 'end_line' => $node->getEndLine(),
                'body_ast' => self::fingerprint($node->stmts), 'return_type' => self::fingerprint($node->returnType)];
        }
        if ($node instanceof PhpParser\Node\Stmt\Property) {
            foreach ($node->props as $property) {
                $this->properties[$this->symbol().'::$'.$property->name] = $this->descriptor($node, $this->symbol().'::$'.$property->name);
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
            && !($node instanceof PhpParser\Node\Expr\ClassConstFetch && strtolower((string) $node->name) === 'class')) {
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
            $apis = array_map('strtolower', ['bind', 'singleton', 'scoped', 'registerContextual', 'when', 'needs', 'give', 'giveTagged', 'giveConfig', 'addContextualBinding', 'whenHasAttribute', 'afterResolvingAttribute', 'resolveFromAttribute', 'build', 'resolve', 'make', 'makeWith', 'get', 'call', 'getClosure', 'extend', 'bindIf', 'singletonIf', 'scopedIf', 'instance', 'alias', 'offsetSet', 'offsetUnset', 'flush', 'bindMethod', 'getContextualConcrete', 'findInContextualBindings', 'hasMethodBinding', 'callMethodBinding', 'detectEnvironment', 'resolveEnvironmentUsing', 'currentEnvironmentIs', 'rebinding', 'beforeResolving', 'resolving', 'afterResolving', 'booting', 'booted', 'registered']);
            if (in_array($identity, ['invoke', 'invokeargs', 'newinstance', 'newinstanceargs', 'newinstancewithoutconstructor', 'setvalue'], true)) {
                $target = $node->var instanceof PhpParser\Node\Expr\New_ ? $this->name($node->var->class) : null;
                $this->member($node, 'reflection_execution', $target, $member);
            }
            if ($member === null || in_array($identity, $apis, true)) { $this->member($node, 'instance_di', null, $member); }
            if (in_array($identity, ['bind', 'singleton', 'scoped', 'registercontextual', 'extend'], true)) {
                $api = $identity === 'registercontextual' ? 'registerContextual' : $identity;
                $abstract = $this->value($node->args[0]->value ?? null);
                $concrete = $node->args[1]->value ?? null;
                $isClosure = $concrete instanceof PhpParser\Node\Expr\Closure || $concrete instanceof PhpParser\Node\Expr\ArrowFunction;
                $row = ['path' => $this->path, 'sha256' => $this->sha256, 'call_span' => $this->span($node), 'enclosing_symbol' => $api === 'registerContextual' ? $this->symbol() : $this->lexical(),
                    'api' => $api, 'receiver' => $this->receiver($node->var), 'record_id' => $api === 'registerContextual' ? $abstract : null,
                    'abstract' => $api === 'registerContextual' ? null : $abstract,
                    'concrete_kind' => $api === 'registerContextual' ? null : ($isClosure ? 'closure' : ($this->value($concrete) !== null || $concrete === null && $abstract !== null ? 'class' : null)),
                    'concrete' => $api === 'registerContextual' || $isClosure ? null : ($this->value($concrete) ?? ($concrete === null ? $abstract : null)),
                    'closure_witness' => $isClosure ? $this->closure($concrete) : null, 'relay_sites' => []];
                $this->registrations[hash('sha256', canonical($row))] = $row;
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
            $positions = ['afterResolving' => 1, 'beforeResolving' => 1, 'resolving' => 1,
                'rebinding' => 1, 'booting' => 0, 'booted' => 0, 'registered' => 0,
                'extend' => 1, 'detectEnvironment' => 0, 'resolveEnvironmentUsing' => 0];
            if (isset($positions[$api])) {
                $callback = $node->args[$positions[$api]]->value ?? null;
                $literal = $callback instanceof PhpParser\Node\Expr\Closure || $callback instanceof PhpParser\Node\Expr\ArrowFunction;
                $this->origins[] = ['api' => $api, 'selector' => $positions[$api] === 1 ? $this->value($node->args[0]->value ?? null) : null,
                    'registration' => $this->descriptor($node, $this->lexical()),
                    'callback' => $literal ? $this->descriptor($callback, $this->lexical()) : null,
                    'witness' => $literal ? $this->closure($callback) : null];
            }
        }
        if ($node instanceof PhpParser\Node\Expr\Closure || $node instanceof PhpParser\Node\Expr\ArrowFunction) {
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

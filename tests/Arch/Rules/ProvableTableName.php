<?php

declare(strict_types=1);

namespace Tests\Arch\Rules;

use Illuminate\Database\Eloquent\Builder;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Encapsed;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Constant\ConstantStringType;

/**
 * Proves a table-name expression.
 *
 * A single PHPStan constant string wins. Otherwise a bounded walk accepts
 * literals, concatenations, `Model::getTable()` / `(new Model)->getTable()`
 * when the model declares a literal table, local assignments of those forms,
 * and a migration helper whose body returns one of them. Anything else is dynamic.
 */
final class ProvableTableName
{
    /** @var array<int, true> */
    private array $seen = [];

    /** @var array<int, true> */
    private array $methods = [];

    private bool $ignoreScope = false;

    public function __construct(
        private readonly ModelTableNames $models,
        private readonly ?Scope $scope = null,
        private readonly ?FileAstIndex $index = null,
    ) {}

    public function models(): ModelTableNames
    {
        return $this->models;
    }

    public function resolve(Expr $expr): TableTarget
    {
        $id = spl_object_id($expr);

        if (isset($this->seen[$id])) {
            return TableTarget::dynamic();
        }

        $this->seen[$id] = true;

        try {
            if (! $this->ignoreScope) {
                $fromScope = $this->fromScope($expr);

                if ($fromScope !== null) {
                    return $fromScope;
                }

                $mirror = $this->index?->mirror($expr);

                if ($mirror instanceof Expr) {
                    return $this->structural($mirror);
                }
            }

            return $this->resolveOnce($expr);
        } finally {
            unset($this->seen[$id]);
        }
    }

    private function structural(Expr $expr): TableTarget
    {
        $previous = $this->ignoreScope;
        $this->ignoreScope = true;

        try {
            return $this->resolve($expr);
        } finally {
            $this->ignoreScope = $previous;
        }
    }

    public function resolveClass(Node $class): ?string
    {
        if (! $class instanceof Name) {
            return null;
        }

        $namespaced = $class->getAttribute('namespacedName');

        if ($namespaced instanceof Name) {
            return ltrim($namespaced->toString(), '\\');
        }

        if ($this->scope !== null && ! $this->ignoreScope) {
            return $this->scope->resolveName($class);
        }

        $name = $class->toString();

        return str_contains($name, '\\') ? ltrim($name, '\\') : null;
    }

    public function targetFromType(Expr $expr): ?TableTarget
    {
        if ($this->scope === null) {
            return null;
        }

        $classes = $this->scope->getType($expr)->getObjectClassNames();

        if (count($classes) !== 1) {
            return count($classes) > 1 ? TableTarget::ambiguous(implode('|', $classes)) : null;
        }

        $table = $this->models->nameOf($classes[0]);

        if ($table !== null) {
            return TableTarget::known($table);
        }

        if (is_a($classes[0], Builder::class, true)
            || is_a($classes[0], \Illuminate\Database\Query\Builder::class, true)) {
            return TableTarget::dynamic();
        }

        return null;
    }

    /**
     * @param  list<string>  $names
     */
    public function argument(StaticCall $call, int $index, array $names = []): ?Expr
    {
        if ($names !== []) {
            foreach ($call->args as $arg) {
                if ($arg instanceof Arg && $arg->name !== null && in_array($arg->name->toString(), $names, true)) {
                    return $arg->value;
                }
            }
        }

        $positional = [];

        foreach ($call->args as $arg) {
            if (! $arg instanceof Arg) {
                continue;
            }

            if ($arg->name === null) {
                $positional[] = $arg->value;
            }
        }

        return $positional[$index] ?? null;
    }

    /** SQL text with unproved interpolations replaced by an empty string. */
    public function looseSql(Expr $expr): ?string
    {
        if ($expr instanceof String_) {
            return $expr->value;
        }

        if ($expr instanceof InterpolatedString || $expr instanceof Encapsed) {
            $sql = '';

            foreach ($expr->parts as $part) {
                if (is_string($part) || $part instanceof InterpolatedStringPart) {
                    $sql .= $part instanceof InterpolatedStringPart ? $part->value : $part;

                    continue;
                }

                if (! $part instanceof Expr) {
                    return null;
                }

                $resolved = $this->resolve($part);
                $sql .= $resolved->isKnown() ? $resolved->name : "''";
            }

            return $sql;
        }

        if ($expr instanceof Concat) {
            $left = $this->looseSql($expr->left);
            $right = $this->looseSql($expr->right);

            return $left === null || $right === null ? null : $left.$right;
        }

        $resolved = $this->resolve($expr);

        return $resolved->isKnown() ? $resolved->name : null;
    }

    private function resolveOnce(Expr $expr): TableTarget
    {
        if ($expr instanceof String_) {
            return TableTarget::known($expr->value);
        }

        if ($expr instanceof InterpolatedString || $expr instanceof Encapsed) {
            return $this->joinParts($expr->parts);
        }

        if ($expr instanceof Concat) {
            return $this->joinParts([$expr->left, $expr->right]);
        }

        if ($expr instanceof ClassConstFetch && $expr->class instanceof Name && $expr->name instanceof Identifier) {
            return $this->classConstant($expr->class, $expr->name->toString());
        }

        if ($expr instanceof MethodCall && $expr->name instanceof Identifier) {
            return $this->methodCall($expr);
        }

        if ($expr instanceof StaticCall && $expr->name instanceof Identifier && strtolower($expr->name->toString()) === 'gettable') {
            return $this->tableOfClass($this->resolveClass($expr->class));
        }

        if ($expr instanceof Variable) {
            $assigned = $this->latestAssignment($expr);

            return $assigned instanceof Expr ? $this->resolve($assigned) : TableTarget::dynamic();
        }

        return TableTarget::dynamic();
    }

    private function fromScope(Expr $expr): ?TableTarget
    {
        if ($this->scope === null || $this->ignoreScope) {
            return null;
        }

        $constants = [];

        foreach ($this->scope->getType($expr)->getConstantStrings() as $constant) {
            if ($constant instanceof ConstantStringType) {
                $constants[] = $constant->getValue();
            }
        }

        $constants = array_values(array_unique($constants));

        if (count($constants) === 1) {
            return TableTarget::known($constants[0]);
        }

        if (count($constants) > 1) {
            return TableTarget::ambiguous(implode('|', $constants));
        }

        return null;
    }

    /**
     * @param  array<int, Expr|string>  $parts
     */
    private function joinParts(array $parts): TableTarget
    {
        $value = '';

        foreach ($parts as $part) {
            if (is_string($part) || $part instanceof InterpolatedStringPart) {
                $value .= $part instanceof InterpolatedStringPart ? $part->value : $part;

                continue;
            }

            if (! $part instanceof Expr) {
                return TableTarget::dynamic();
            }

            $resolved = $this->resolve($part);

            if (! $resolved->isKnown()) {
                return $resolved;
            }

            $value .= $resolved->name;
        }

        return TableTarget::known($value);
    }

    private function classConstant(Name $class, string $constant): TableTarget
    {
        $className = $this->resolveClass($class);

        if ($className === null || ! class_exists($className)) {
            return TableTarget::dynamic();
        }

        $reflection = new \ReflectionClass($className);

        if (! $reflection->hasConstant($constant)) {
            return TableTarget::dynamic();
        }

        $value = $reflection->getReflectionConstant($constant)?->getValue();

        return is_string($value) && $value !== '' ? TableTarget::known($value) : TableTarget::dynamic();
    }

    private function methodCall(MethodCall $expr): TableTarget
    {
        $name = strtolower($expr->name instanceof Identifier ? $expr->name->toString() : '');

        if ($name === 'gettable') {
            return $this->tableOfReceiver($expr->var);
        }

        if ($expr->var instanceof Variable && $expr->var->name === 'this' && $expr->name instanceof Identifier) {
            return $this->helperReturn($expr, $expr->name->toString());
        }

        return TableTarget::dynamic();
    }

    private function tableOfReceiver(Expr $receiver): TableTarget
    {
        if ($receiver instanceof New_ || $receiver instanceof StaticCall) {
            return $this->tableOfClass($this->resolveClass($receiver instanceof New_ ? $receiver->class : $receiver->class));
        }

        $typed = $this->targetFromType($receiver);

        return $typed ?? TableTarget::dynamic();
    }

    private function tableOfClass(?string $class): TableTarget
    {
        if ($class === null) {
            return TableTarget::dynamic();
        }

        $table = $this->models->nameOf($class);

        return $table === null ? TableTarget::dynamic() : TableTarget::known($table);
    }

    private function helperReturn(MethodCall $origin, string $method): TableTarget
    {
        $classMethod = $this->findMethod($origin, $method);

        if ($classMethod === null) {
            return TableTarget::dynamic();
        }

        $id = spl_object_id($classMethod);

        if (isset($this->methods[$id])) {
            return TableTarget::dynamic();
        }

        $this->methods[$id] = true;

        try {
            $names = [];

            foreach ($this->returnsOf($classMethod) as $return) {
                if (! $return->expr instanceof Expr) {
                    return TableTarget::dynamic();
                }

                $resolved = $this->resolve($return->expr);

                if (! $resolved->isKnown()) {
                    return $resolved;
                }

                $names[] = $resolved->name;
            }
        } finally {
            unset($this->methods[$id]);
        }

        $names = array_values(array_unique($names));

        if (count($names) === 1) {
            return TableTarget::known($names[0]);
        }

        return $names === [] ? TableTarget::dynamic() : TableTarget::ambiguous(implode('|', $names));
    }

    private function findMethod(Node $origin, string $method): ?ClassMethod
    {
        $node = $origin;

        while ($node = $node->getAttribute('parent')) {
            if (! $node instanceof Node) {
                return null;
            }

            if ($node instanceof ClassLike) {
                foreach ($node->getMethods() as $candidate) {
                    if (strtolower($candidate->name->toString()) === strtolower($method)) {
                        return $candidate;
                    }
                }

                return null;
            }
        }

        return null;
    }

    /** @return list<Return_> */
    private function returnsOf(ClassMethod $method): array
    {
        $returns = [];
        $this->collectReturns($method->stmts ?? [], $returns);

        return $returns;
    }

    /**
     * @param  array<int, Node|null>  $nodes
     * @param  list<Return_>  $returns
     */
    private function collectReturns(array $nodes, array &$returns): void
    {
        foreach ($nodes as $node) {
            if (! $node instanceof Node || $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction || $node instanceof ClassLike) {
                continue;
            }

            if ($node instanceof Return_) {
                $returns[] = $node;
            }

            $this->collectReturns($this->children($node), $returns);
        }
    }

    private function latestAssignment(Variable $variable): ?Expr
    {
        if (! is_string($variable->name)) {
            return null;
        }

        $function = $this->enclosingFunction($variable);

        if ($function === null) {
            return null;
        }

        $best = null;
        $bestLine = -1;
        $this->collectAssignments($function->stmts ?? [], $variable->getStartLine(), $variable->name, $best, $bestLine);

        return $best;
    }

    private function enclosingFunction(Node $origin): ?Node
    {
        $node = $origin;

        while ($node = $node->getAttribute('parent')) {
            if (! $node instanceof Node) {
                return null;
            }

            if ($node instanceof ClassMethod || $node instanceof Node\Stmt\Function_ || $node instanceof Expr\Closure) {
                return $node;
            }
        }

        return null;
    }

    /**
     * @param  array<int, Node|null>  $nodes
     */
    private function collectAssignments(array $nodes, int $beforeLine, string $name, ?Expr &$best, int &$bestLine): void
    {
        foreach ($nodes as $node) {
            if (! $node instanceof Node || $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction || $node instanceof ClassLike) {
                continue;
            }

            if ($node instanceof Expression && $node->expr instanceof Assign) {
                $node = $node->expr;
            }

            if ($node instanceof Assign
                && $node->var instanceof Variable
                && $node->var->name === $name
                && $node->getStartLine() < $beforeLine
                && $node->getStartLine() >= $bestLine) {
                $best = $node->expr;
                $bestLine = $node->getStartLine();
            }

            $this->collectAssignments($this->children($node), $beforeLine, $name, $best, $bestLine);
        }
    }

    /** @return list<Node> */
    private function children(Node $node): array
    {
        $children = [];

        foreach ($node->getSubNodeNames() as $subName) {
            $value = $node->$subName;

            if ($value instanceof Node) {
                $children[] = $value;
            } elseif (is_array($value)) {
                foreach ($value as $item) {
                    if ($item instanceof Node) {
                        $children[] = $item;
                    }
                }
            }
        }

        return $children;
    }
}

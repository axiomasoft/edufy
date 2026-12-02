<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Collectors;

use Illuminate\Contracts\Container\Container;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\ObjectType;

/** @implements Collector<MethodCall, list<array<string, mixed>>> */
final class ContainerPortBindingCollector implements Collector
{
    private const METHODS = ['bind', 'bindIf', 'singleton', 'singletonIf', 'scoped', 'scopedIf'];

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if (! $node->name instanceof Node\Identifier || ! in_array($node->name->name, self::METHODS, true)
            || $node->isFirstClassCallable() || ! (new ObjectType(Container::class))->isSuperTypeOf($scope->getType($node->var))->yes()) {
            return null;
        }
        $abstract = CallEdgeCollector::constantString(CallEdgeCollector::argument($node, 0, 'abstract'), $scope);
        $expr = CallEdgeCollector::argument($node, 1, 'concrete');
        $concretes = [];
        if ($expr instanceof Expr\ArrowFunction || $expr instanceof Expr\Closure) {
            // Only returned objects are bindings. Constructor arguments and nested factories are dependencies.
            foreach ($expr instanceof Expr\ArrowFunction ? [$expr->expr] : $this->returns($expr->stmts) as $value) {
                array_push($concretes, ...$this->resultClasses($value, $scope));
            }
            foreach ($scope->getType($expr)->getCallableParametersAcceptors($scope) as $acceptor) {
                array_push($concretes, ...$acceptor->getReturnType()->getObjectClassNames());
            }
            $concretes = array_filter($concretes, static function (string $name): bool {
                $class = (new ObjectType($name))->getClassReflection();

                return $class !== null && $class->isClass() && ! $class->isAbstract();
            });
        } elseif ($expr !== null) {
            foreach ($scope->getType($expr)->getConstantStrings() as $string) {
                $concretes[] = ltrim($string->getValue(), '\\');
            }
        } elseif ($abstract !== null) {
            $concretes[] = $abstract;
        }

        $concretes = array_values(array_unique($concretes));
        sort($concretes, SORT_STRING);
        $unavailable = array_values(array_filter($concretes, static fn ($name) => str_contains($name, '\\Unavailable\\')
            || str_starts_with(basename(str_replace('\\', '/', $name)), 'Unavailable')));
        $live = array_values(array_diff($concretes, $unavailable));
        $kind = match (true) {
            $abstract === null || $concretes === [] => 'unresolved',
            $unavailable === [] => 'live_only',
            $live === [] => 'unavailable_only',
            default => 'conditional_live_or_unavailable',
        };

        return [['abstract' => $abstract, 'binding_kind' => $kind, 'concretes' => $concretes, 'live_concretes' => $live, 'unavailable_concretes' => $unavailable,
            'method' => $node->name->name, 'provider_class' => $scope->getClassReflection()?->getName(), 'provider_method' => $scope->getFunctionName(),
            'line' => $node->getStartLine(), 'gaps' => $kind === 'unresolved' ? ['unresolved container binding'] : []]];
    }

    private function returns(array $nodes): iterable
    {
        foreach ($nodes as $node) {
            if ($node instanceof Node\Stmt\Return_ && $node->expr !== null) {
                yield $node->expr;
            } elseif ($node instanceof Node\Stmt && ! $node instanceof Node\FunctionLike && ! $node instanceof Node\Stmt\ClassLike) {
                foreach ($node->getSubNodeNames() as $field) {
                    $value = $node->$field;
                    yield from $this->returns(is_array($value) ? $value : [$value]);
                }
            }
        }
    }

    private function resultClasses(Expr $expr, Scope $scope): array
    {
        if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name) {
            return [$scope->resolveName($expr->class)];
        }
        if ($expr instanceof Expr\Ternary) {
            return array_merge($this->resultClasses($expr->if ?? $expr->cond, $scope), $this->resultClasses($expr->else, $scope));
        }
        if ($expr instanceof Expr\BinaryOp\Coalesce) {
            return array_merge($this->resultClasses($expr->left, $scope), $this->resultClasses($expr->right, $scope));
        }

        return $scope->getType($expr)->getObjectClassNames();
    }
}

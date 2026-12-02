<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Collectors;

use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;
use Illuminate\Support\Facades\DB;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/** @implements Collector<Node, list<array<string, mixed>>> */
final class CallEdgeCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public static function argument(CallLike $call, int $index, string $name): ?Expr
    {
        foreach ($call->getRawArgs() as $i => $arg) {
            if ($arg instanceof Node\Arg && ($arg->name?->name === $name || ($arg->name === null && $i === $index))) {
                return $arg->value;
            }
        }

        return null;
    }

    public static function constantString(?Expr $expr, Scope $scope): ?string
    {
        if ($expr === null) {
            return null;
        }
        $strings = $scope->getType($expr)->getConstantStrings();

        return count($strings) === 1 ? $strings[0]->getValue() : null;
    }

    /** @return list<string> */
    public static function receiverClasses(Expr $receiver, Scope $scope): array
    {
        $contract = null;
        if ($receiver instanceof StaticCall && $receiver->class instanceof Name && $receiver->class->getLast() === 'OwnerAdmission' && $receiver->name instanceof Identifier && $receiver->name->name === 'resolve') {
            $contract = self::argument($receiver, 1, 'contract');
        } elseif ($receiver instanceof Expr\FuncCall && $receiver->name instanceof Name && $receiver->name->toString() === 'app') {
            $contract = self::argument($receiver, 0, 'abstract');
        }
        $class = self::constantString($contract, $scope);
        if ($class !== null) {
            return [$class];
        }
        $classes = $scope->getType($receiver)->getObjectClassNames();
        if ($classes === [] && $receiver instanceof MethodCall && $receiver->name instanceof Identifier
            && in_array($receiver->name->name, ['make', 'makeWith'], true)) {
            $class = self::constantString(self::argument($receiver, 0, 'abstract'), $scope);
            if ($class !== null) {
                return [$class];
            }
        }

        return $classes;
    }

    private function edges(CallLike $call, Scope $scope, string $from): array
    {
        if ($call instanceof New_ && $call->class instanceof Name) {
            $method = '__construct';
            $classes = [$scope->resolveName($call->class)];
            $kind = 'new';
        } elseif (($call instanceof MethodCall || $call instanceof StaticCall) && $call->name instanceof Identifier) {
            $method = $call->name->name;
            if ($call instanceof MethodCall) {
                $classes = self::receiverClasses($call->var, $scope);
                $kind = 'method';
            } else {
                $classes = $call->class instanceof Name ? [$scope->resolveName($call->class)] : $scope->getType($call->class)->getObjectClassNames();
                $kind = 'static';
            }
        } else {
            return [];
        }

        $rows = [];
        foreach ($classes as $class) {
            $boundary = $method === 'transaction' && ($call instanceof MethodCall || $class === DB::class);
            $rows[] = ['from' => $from, 'to' => $class.'::'.$method, 'kind' => $boundary ? 'tx_boundary' : $kind, 'commit_boundary' => $boundary, 'line' => $call->getStartLine()];
        }

        return $rows;
    }

    private function isTransition(New_ $node, Scope $scope): bool
    {
        return $node->class instanceof Name
            && in_array($scope->resolveName($node->class), [NamedTransition::class, NamedCreationTransition::class], true);
    }

    private const CALLBACK_ROLES = [3 => 'guard', 4 => 'policy', 5 => 'action', 6 => 'after'];

    /** Resolve shared guards and closure factories assigned locally before the transition definitions. */
    private function sharedTransitionEdges(Node\Stmt\ClassMethod $method, Scope $scope): array
    {
        $closures = [];
        $rows = [];
        $finder = new NodeFinder;
        foreach ($method->stmts ?? [] as $stmt) {
            if ($stmt instanceof Node\Stmt\Expression && $stmt->expr instanceof Expr\Assign
                && $stmt->expr->var instanceof Expr\Variable && is_string($stmt->expr->var->name)) {
                $value = $stmt->expr->expr;
                if ($value instanceof Expr\Closure || $value instanceof Expr\ArrowFunction) {
                    $closures[$stmt->expr->var->name] = $value;

                    continue;
                }
                unset($closures[$stmt->expr->var->name]);
            }
            if (! $closures) {
                continue;
            }
            foreach ($finder->findInstanceOf($stmt, New_::class) as $definition) {
                if (! $this->isTransition($definition, $scope)) {
                    continue;
                }
                $edge = self::constantString(self::argument($definition, 0, 'name'), $scope);
                if ($edge === null) {
                    continue;
                }
                foreach (self::CALLBACK_ROLES as $index => $role) {
                    $callback = self::argument($definition, $index, $role);
                    $variables = $callback instanceof Expr\Variable ? [$callback] : [];
                    if ($callback !== null) {
                        foreach ($finder->findInstanceOf($callback, Expr\FuncCall::class) as $call) {
                            if ($call->name instanceof Expr\Variable) {
                                $variables[] = $call->name;
                            }
                        }
                    }
                    foreach ($variables as $variable) {
                        $closure = is_string($variable->name) ? ($closures[$variable->name] ?? null) : null;
                        if ($closure !== null) {
                            foreach ($finder->findInstanceOf($closure, CallLike::class) as $nested) {
                                array_push($rows, ...$this->edges($nested, $scope, $edge));
                            }
                        }
                    }
                }
            }
        }

        return $rows;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if ($node instanceof Node\Stmt\ClassMethod) {
            return $this->sharedTransitionEdges($node, $scope) ?: null;
        }
        if (! $node instanceof CallLike) {
            return null;
        }
        $class = $scope->getClassReflection();
        $method = $scope->getFunctionName();
        if ($class === null || $method === null || $node->isFirstClassCallable()) {
            return null;
        }
        $from = $class->getName().'::'.$method;
        $rows = $this->edges($node, $scope, $from);
        $fire = $node instanceof MethodCall && $node->name instanceof Identifier && $node->name->name === 'fire';
        $definition = $node instanceof New_ && $this->isTransition($node, $scope);
        if ($fire || $definition) {
            $edge = self::constantString(self::argument($node, 0, $fire ? 'edge' : 'name'), $scope);
            if ($edge !== null) {
                $rows[] = ['from' => $from, 'to' => $edge, 'kind' => $fire ? 'fsm_fire' : 'fsm_definition', 'commit_boundary' => false, 'line' => $node->getStartLine()];
                if ($definition) {
                    foreach (self::CALLBACK_ROLES as $index => $role) {
                        $callback = self::argument($node, $index, $role);
                        if ($callback instanceof Expr\Closure || $callback instanceof Expr\ArrowFunction) {
                            foreach ((new NodeFinder)->findInstanceOf($callback, CallLike::class) as $nested) {
                                array_push($rows, ...$this->edges($nested, $scope, $edge));
                            }
                        }
                    }
                }
            }
        }

        return $rows ?: null;
    }
}

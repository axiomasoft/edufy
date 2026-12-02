<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Collectors;

use Edufy\Wire\Server\HandlerRegistry;
use Illuminate\Support\Facades\DB;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\ObjectType;

/** @implements Collector<MethodCall, list<array<string, mixed>>> */
final class WireHandlerBindingCollector implements Collector
{
    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if (! $node->name instanceof Identifier || $node->name->name !== 'bind' || $node->isFirstClassCallable()) {
            return null;
        }
        $receiver = $scope->getType($node->var);
        $id = CallEdgeCollector::constantString(CallEdgeCollector::argument($node, 0, 'operationId'), $scope);
        if (! (new ObjectType(HandlerRegistry::class))->isSuperTypeOf($receiver)->yes()
            && ! ($receiver->getObjectClassNames() === [] && $node->var instanceof Expr\Variable && $node->var->name === 'handlers'
                && preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/D', $id ?? ''))) {
            return null;
        }

        $positions = [1 => 'handler', 'authorizer', 'preparer', 'revalidator', 'observe_replay'];
        $aliases = ['authorize' => 'authorizer', 'prepare' => 'preparer', 'revalidate' => 'revalidator', 'observeReplay' => 'observe_replay'];
        $slots = [];
        $gaps = $id === null ? ['dynamic operation ID in HandlerRegistry::bind'] : [];
        foreach ($node->getArgs() as $index => $arg) {
            $name = $arg->name?->name;
            $slot = $name !== null ? ($aliases[$name] ?? $name) : ($positions[$index] ?? null);
            if (! in_array($slot, $positions, true) || $scope->getType($arg->value)->isNull()->yes()) {
                continue;
            }
            $targets = [];
            $issues = [];
            $this->visit($arg->value, $scope, [], $targets, $issues, true);
            if ($targets === []) {
                $issues[] = 'unresolved callback';
            }
            foreach (array_unique($issues) as $issue) {
                $gaps[] = "{$id}.{$slot}: {$issue}";
            }
            sort($targets);
            $slots[$slot] = array_values(array_unique($targets, SORT_REGULAR));
        }
        ksort($slots);

        return [['operation_id' => $id, 'resolution' => $gaps === [] ? 'resolved' : 'partial', 'slots' => $slots, 'line' => $node->getStartLine(), 'gaps' => $gaps]];
    }

    private function visit(Node $node, Scope $scope, array $wrappers, array &$targets, array &$issues, bool $callback = false, array $parameters = []): void
    {
        if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
            foreach ($node->params as $param) {
                if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                    $parameters[$param->var->name] = true;
                }
            }
        }
        // The bind-site scope describes captured services. Callback parameters belong to the inner scope.
        $parameterCall = $node instanceof MethodCall && $node->var instanceof Expr\Variable
            && is_string($node->var->name) && isset($parameters[$node->var->name]);
        $classes = [];
        $method = null;
        $targetCall = $node instanceof StaticCall || ($node instanceof MethodCall && ! $parameterCall);
        if ($targetCall) {
            $method = $node->name instanceof Identifier ? $node->name->name : null;
            $classes = $node instanceof MethodCall ? CallEdgeCollector::receiverClasses($node->var, $scope)
                : ($node->class instanceof Name ? [$scope->resolveName($node->class)] : []);
        } elseif ($callback && $node instanceof Expr\Array_ && count($node->items) === 2 && isset($node->items[0], $node->items[1])) {
            $object = $node->items[0]->value;
            $method = CallEdgeCollector::constantString($node->items[1]->value, $scope);
            $classes = $scope->getType($object)->getObjectClassNames();
            if ($classes === [] && ($class = CallEdgeCollector::constantString($object, $scope)) !== null) {
                $classes = [$class];
            }
        }
        if (($targetCall || $method !== null) && ! in_array($method, ['make', 'makeWith'], true)) {
            if ($method === null || $classes === []) {
                $issues[] = 'unresolved method or receiver';
            }
            foreach ($classes as $class) {
                $short = basename(str_replace('\\', '/', $class));
                if (($class === DB::class && $method === 'transaction')
                    || ($short === 'TenantContext' && $method === 'runFor') || ($short === 'TenantSqlTransaction' && $method === 'run')) {
                    $wrappers[] = $short.'::'.$method;
                } elseif ($method !== null) {
                    $targets[] = ['class' => $class, 'method' => $method, 'wrapped_in' => array_values(array_unique($wrappers))];
                }
            }
        }

        foreach ($node->getSubNodeNames() as $field) {
            $children = $node->$field;
            foreach (is_array($children) ? $children : [$children] as $child) {
                if ($child instanceof Node) {
                    $this->visit($child, $scope, $wrappers, $targets, $issues, parameters: $parameters);
                }
            }
        }
    }
}

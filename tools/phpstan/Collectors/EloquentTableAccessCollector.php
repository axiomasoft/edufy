<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Collectors;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ObjectType;

/** @implements Collector<Node, list<array<string, mixed>>> */
final class EloquentTableAccessCollector implements Collector
{
    public function __construct(private ReflectionProvider $reflectionProvider) {}

    public function getNodeType(): string
    {
        return Node::class;
    }

    private function modelTable(Node\Stmt\Class_ $class, Scope $scope): ?array
    {
        $name = $class->namespacedName?->toString();
        if ($name === null || ! $this->reflectionProvider->hasClass($name)) {
            return null;
        }
        $reflection = $this->reflectionProvider->getClass($name);
        if ($reflection->isAbstract() || ! $reflection->isSubclassOf(Model::class)) {
            return null;
        }
        $symbol = $reflection->getName();
        $table = null;
        $source = 'eloquent_convention';
        $line = $class->getStartLine();
        if ($reflection->getNativeMethod('getTable')->getDeclaringClass()->getName() !== Model::class) {
            $source = 'getTable';
            $returns = $reflection->getNativeMethod('getTable')->getOnlyVariant()->getReturnType()->getConstantStrings();
            if (count($returns) === 1) {
                $table = $returns[0]->getValue();
            } else {
                $body = $class->getMethod('getTable')?->stmts;
                if (count($body ?? []) === 1 && $body[0] instanceof Node\Stmt\Return_) {
                    $expr = $body[0]->expr;
                    $table = $expr instanceof Node\Scalar\String_ ? $expr->value : null;
                }
            }
        } else {
            foreach ($class->attrGroups as $group) {
                foreach ($group->attrs as $attr) {
                    if ($scope->resolveName($attr->name) === Table::class) {
                        foreach ($attr->args as $i => $arg) {
                            if ($arg->name?->name === 'name' || ($arg->name === null && $i === 0)) {
                                $source = 'attribute';
                                $table = CallEdgeCollector::constantString($arg->value, $scope);
                                $line = $attr->getStartLine();
                            }
                        }
                    }
                }
            }
            if ($source === 'eloquent_convention' && ($property = $class->getProperty('table')) !== null) {
                foreach ($property->props as $item) {
                    if ($item->name->name === 'table') {
                        $source = 'property';
                        $table = CallEdgeCollector::constantString($item->default, $scope);
                        $line = $item->getStartLine();
                    }
                }
            }
            if ($source === 'eloquent_convention') {
                $property = $reflection->getNativeReflection()->getProperty('table');
                if ($property->getDeclaringClass()->getName() !== Model::class) {
                    $inherited = $property->getDefaultValue();
                    $source = 'property';
                    $table = is_string($inherited) ? $inherited : null;
                }
            }
            if ($source === 'eloquent_convention') {
                $table = Str::snake(Str::pluralStudly(class_basename($symbol)));
            }
        }

        return [['kind' => 'eloquent_model', 'source' => $source, 'symbol' => $symbol, 'table' => $table, 'line' => $line,
            'gaps' => $table === null ? ['non-literal model table for '.$symbol] : []]];
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        // InClassNode supplies the declaring class scope for self:: constants in attributes and properties.
        if ($node::class === InClassNode::class && $node->getOriginalNode() instanceof Node\Stmt\Class_) {
            return $this->modelTable($node->getOriginalNode(), $scope);
        }

        if ((! $node instanceof StaticCall && ! $node instanceof MethodCall) || ! $node->name instanceof Node\Identifier || $node->isFirstClassCallable()) {
            return null;
        }
        $name = $node->name->name;
        if (! in_array($name, ['table', 'select', 'insert', 'update', 'delete', 'statement'], true)) {
            return null;
        }
        if ($node instanceof StaticCall) {
            $class = $node->class instanceof Node\Name ? $scope->resolveName($node->class) : null;
            if ($class !== DB::class && ! ($class === Schema::class && $name === 'table')) {
                return null;
            }
        } elseif ($name !== 'table' || ! (new ObjectType(ConnectionInterface::class))->isSuperTypeOf($scope->getType($node->var))->yes()) {
            return null;
        }

        $query = CallEdgeCollector::constantString(CallEdgeCollector::argument($node, 0, $name === 'table' ? 'table' : 'query'), $scope);
        $kind = $name === 'table' ? 'query_builder' : 'raw_sql';
        $tables = [];
        if ($query !== null) {
            if ($name === 'table') {
                $tables[] = preg_split('/\s+as\s+/i', $query, 2)[0];
            } else {
                preg_match_all('/\b(?:FROM|JOIN|INTO|UPDATE)\s+["`]?([a-z_][\w$]*(?:\.[a-z_][\w$]*)?)["`]?/i', $query, $matches);
                $tables = array_unique($matches[1]);
            }
        }
        $rows = [];
        foreach ($tables ?: [null] as $table) {
            $rows[] = ['kind' => $kind, 'table' => $table, 'symbol' => $scope->getClassReflection()?->getName(), 'line' => $node->getStartLine(),
                'gaps' => $table === null ? ["unresolved table in {$name}()"] : []];
        }

        return $rows;
    }
}

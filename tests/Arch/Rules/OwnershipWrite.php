<?php

declare(strict_types=1);

namespace Tests\Arch\Rules;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;

/**
 * Write expressions from the inv.122 contract: Eloquent, query builder, SQL, and DDL.
 * A read of a foreign table is not a target.
 */
final class OwnershipWrite
{
    /** @var list<string> */
    private const METHOD_WRITES = [
        'insert', 'insertgetid', 'insertorignore', 'insertusing',
        'update', 'updateorinsert', 'upsert',
        'delete', 'truncate', 'increment', 'decrement',
        'forcedelete', 'forcedeletequietly',
        'save', 'savequietly', 'updatequietly', 'deletequietly', 'push',
        'create', 'createquietly', 'forcecreate', 'forcecreatequietly',
        'updateorcreate', 'firstorcreate', 'createorfirst',
        'destroy', 'destroyquietly',
    ];

    /** @var list<string> */
    private const FACTORY_WRITES = [
        'create', 'createmany', 'createquietly', 'createone',
    ];

    /** @var list<string> */
    private const SQL_METHODS = [
        'insert', 'update', 'delete', 'statement', 'unprepared', 'affectingstatement', 'select', 'selectone', 'scalar',
    ];

    public function __construct(private readonly ProvableTableName $names) {}

    /** @return list<TableTarget> */
    public function targets(Expr $expr): array
    {
        if ($expr instanceof StaticCall) {
            return $this->staticTargets($expr);
        }

        if ($expr instanceof MethodCall && $expr->name instanceof Identifier) {
            return $this->methodTargets($expr, strtolower($expr->name->toString()));
        }

        return [];
    }

    /** @return list<TableTarget> */
    private function staticTargets(StaticCall $call): array
    {
        if (! $call->name instanceof Identifier) {
            return [];
        }

        $class = $this->names->resolveClass($call->class);
        $method = strtolower($call->name->toString());

        if ($class === 'Illuminate\\Support\\Facades\\DB') {
            if ($method === 'table') {
                return [];
            }

            if (in_array($method, self::SQL_METHODS, true)) {
                return $this->sqlTargets($this->names->argument($call, 0, ['query']));
            }

            return [];
        }

        if ($class === 'Illuminate\\Support\\Facades\\Schema') {
            if (in_array($method, ['create', 'table', 'drop', 'dropifexists'], true)) {
                return [$this->expressionTarget($this->names->argument($call, 0))];
            }

            if ($method === 'rename') {
                return [
                    $this->expressionTarget($this->names->argument($call, 0)),
                    $this->expressionTarget($this->names->argument($call, 1)),
                ];
            }

            return [];
        }

        if ($class !== null && in_array($method, self::METHOD_WRITES, true)) {
            $table = $this->names->models()->nameOf($class);

            return $table === null ? [] : [TableTarget::known($table)];
        }

        return [];
    }

    /** @return list<TableTarget> */
    private function methodTargets(MethodCall $expr, string $name): array
    {
        $factory = $this->factoryTarget($expr, $name);

        if ($factory !== null) {
            return [$factory];
        }

        if (! in_array($name, self::METHOD_WRITES, true)) {
            return [];
        }

        $root = $expr->var;

        while ($root instanceof MethodCall || $root instanceof NullsafeMethodCall) {
            $root = $root->var;
        }

        if ($root instanceof StaticCall && $this->isDbTable($root)) {
            return [$this->expressionTarget($this->names->argument($root, 0))];
        }

        if ($root instanceof StaticCall || $root instanceof New_) {
            $class = $this->names->resolveClass($root->class);
            $table = $class === null ? null : $this->names->models()->nameOf($class);

            if ($table !== null) {
                return [TableTarget::known($table)];
            }
        }

        $typed = $this->names->targetFromType($expr->var);

        return $typed === null ? [] : [$typed];
    }

    private function factoryTarget(MethodCall $expr, string $name): ?TableTarget
    {
        if (! in_array($name, self::FACTORY_WRITES, true)) {
            return null;
        }

        if (! $expr->var instanceof MethodCall
            || ! $expr->var->name instanceof Identifier
            || strtolower($expr->var->name->toString()) !== 'factory') {
            return null;
        }

        $receiver = $expr->var->var;
        $class = null;

        if ($receiver instanceof StaticCall || $receiver instanceof New_) {
            $class = $this->names->resolveClass($receiver->class);
        }

        if ($class === null) {
            return TableTarget::dynamic();
        }

        $table = $this->names->models()->nameOf($class);

        return $table === null ? null : TableTarget::known($table);
    }

    private function isDbTable(StaticCall $call): bool
    {
        return $this->names->resolveClass($call->class) === 'Illuminate\\Support\\Facades\\DB'
            && $call->name instanceof Identifier
            && strtolower($call->name->toString()) === 'table';
    }

    /** @return list<TableTarget> */
    private function sqlTargets(?Expr $sql): array
    {
        if (! $sql instanceof Expr) {
            return [TableTarget::dynamic()];
        }

        $resolved = $this->names->resolve($sql);
        $sqlText = $resolved->isKnown() ? $resolved->name : $this->names->looseSql($sql);

        if ($sqlText === null) {
            return [$resolved->kind === 'ambiguous' ? $resolved : TableTarget::dynamic()];
        }

        $access = SqlTableReference::statementAccess($sqlText);

        if ($access['access'] !== 'write') {
            return [];
        }

        if ($access['tables'] === []) {
            return [TableTarget::dynamic()];
        }

        return array_map(
            static fn (string $table): TableTarget => TableTarget::known($table),
            $access['tables'],
        );
    }

    private function expressionTarget(?Expr $expr): TableTarget
    {
        return $expr instanceof Expr ? $this->names->resolve($expr) : TableTarget::dynamic();
    }
}

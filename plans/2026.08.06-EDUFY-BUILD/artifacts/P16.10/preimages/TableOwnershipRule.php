<?php

declare(strict_types=1);

namespace Tests\Arch\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Platform\Application\Registry\ModuleRegistryReader;

/** @implements Rule<StaticCall> */
final class TableOwnershipRule implements Rule
{
    private static ?TableOwnershipResolver $resolver = null;

    public function getNodeType(): string
    {
        return StaticCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $file = $scope->getFile();

        if ($this->shouldSkipFile($file)) {
            return [];
        }

        $module = $this->moduleFor($file);

        if ($module === null || ! $node->class instanceof Name || ! $node->name instanceof Identifier) {
            return [];
        }

        $class = $scope->resolveName($node->class);

        if (! in_array($class, [
            'Illuminate\\Support\\Facades\\DB',
            'Illuminate\\Support\\Facades\\Schema',
        ], true)) {
            return [];
        }

        $method = $node->name->toString();
        $isTableTarget = ($class === 'Illuminate\\Support\\Facades\\DB' && $method === 'table')
            || ($class === 'Illuminate\\Support\\Facades\\Schema'
                && in_array($method, ['create', 'table', 'drop', 'dropIfExists', 'rename'], true));

        if (! $isTableTarget) {
            return [];
        }

        $target = $node->args[0]->value ?? null;

        if (! $target instanceof Node\Scalar\String_) {
            return [RuleErrorBuilder::message(
                "Table ownership: {$module} uses a dynamic table target; use a literal table owned by the module or an owner facade."
            )->identifier('edufy.tableOwnership.dynamic')->build()];
        }

        $table = SqlTableReference::normalize($target->value);

        if (SqlTableReference::isSystemRelation($target->value)) {
            return [];
        }

        $violation = $this->resolver()->tableAccessViolation($module, $table);

        if ($violation === null) {
            return [];
        }

        return [RuleErrorBuilder::message(
            "Table ownership: {$module} must not access {$target->value}; {$violation}."
        )->identifier('edufy.tableOwnership.foreign')->build()];
    }

    private function shouldSkipFile(string $file): bool
    {
        return str_contains($file, '/database/migrations/')
            || str_contains($file, '/database/factories/');
    }

    private function moduleFor(string $file): ?string
    {
        if (! preg_match('#/Modules/([^/]+)/#', $file, $matches)) {
            return null;
        }

        return $matches[1];
    }

    private function resolver(): TableOwnershipResolver
    {
        if (self::$resolver !== null) {
            return self::$resolver;
        }

        return self::$resolver = new TableOwnershipResolver(ModuleRegistryReader::fromProjectMap());
    }
}

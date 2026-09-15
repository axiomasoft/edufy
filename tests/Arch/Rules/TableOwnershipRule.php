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

/** @implements Rule<StaticCall> */
final class TableOwnershipRule implements Rule
{
    /** @var array<string, string>|null */
    private static ?array $owners = null;

    public function getNodeType(): string
    {
        return StaticCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $module = $this->moduleFor($scope->getFile());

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

        $owner = $this->owners()[$target->value] ?? null;

        if ($owner === $module) {
            return [];
        }

        $reason = $owner === null ? 'has no owner in the module registry' : "belongs to {$owner}";

        return [RuleErrorBuilder::message(
            "Table ownership: {$module} must not access {$target->value}; it {$reason}."
        )->identifier('edufy.tableOwnership.foreign')->build()];
    }

    private function moduleFor(string $file): ?string
    {
        if (! preg_match('#/Modules/([^/]+)/#', $file, $matches)) {
            return null;
        }

        return $matches[1];
    }

    /** @return array<string, string> */
    private function owners(): array
    {
        if (self::$owners !== null) {
            return self::$owners;
        }

        $contents = file_get_contents(dirname(__DIR__, 3).'/docs/03_Dev/design/19_MODULE_MAP.md');

        if ($contents === false || ! preg_match('/```json\s*(\{.*?\})\s*```/s', $contents, $matches)) {
            throw new \RuntimeException('Cannot read the module registry for table ownership checks.');
        }

        /** @var array{modules: list<array{name: string, owns_tables: list<string>}>} $registry */
        $registry = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        $owners = [];

        foreach ($registry['modules'] as $module) {
            foreach ($module['owns_tables'] as $table) {
                $owners[$table] = $module['name'];
            }
        }

        return self::$owners = $owners;
    }
}

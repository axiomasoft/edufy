<?php

declare(strict_types=1);

namespace Tests\Arch\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Platform\Application\Registry\ModuleRegistryReader;

/**
 * Inv.122 write ownership. One resolver reads the module map; proved constant
 * names (including migration helpers and Model::getTable()) are checked;
 * unknown write targets stay red. Reads are not writes.
 *
 * @implements Rule<Expr>
 */
final class TableOwnershipRule implements Rule
{
    private static ?OwnershipDecision $decision = null;

    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node instanceof Expr) {
            return [];
        }

        $module = $this->moduleFor($scope->getFile());

        if ($module === null) {
            return [];
        }

        $names = new ProvableTableName(new ModelTableNames, $scope, FileAstIndex::forFile($scope->getFile()));
        $errors = [];

        foreach ((new OwnershipWrite($names))->targets($node) as $target) {
            $error = $this->decision()->error($module, $target);

            if ($error === null) {
                continue;
            }

            $errors[] = RuleErrorBuilder::message($error['message'])
                ->identifier($error['identifier'])
                ->build();
        }

        return $errors;
    }

    private function moduleFor(string $file): ?string
    {
        if (! preg_match('#/(?:Modules|modules/[^/]+)/([^/]+)/#', $file, $matches)) {
            return null;
        }

        return $matches[1];
    }

    private function decision(): OwnershipDecision
    {
        return self::$decision ??= new OwnershipDecision(
            new TableOwnershipResolver(ModuleRegistryReader::fromProjectMap()),
        );
    }
}

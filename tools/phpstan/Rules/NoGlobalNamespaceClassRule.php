<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Bans named classes/interfaces/traits/enums in the global namespace.
 *
 * @implements Rule<ClassLike>
 */
final class NoGlobalNamespaceClassRule implements Rule
{
    public function getNodeType(): string
    {
        return ClassLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node->name === null || $scope->getNamespace() !== null) {
            return [];
        }

        return [RuleErrorBuilder::message("Named type {$node->name->toString()} must declare a namespace.")->identifier('edufy.noGlobalClass')->build()];
    }
}

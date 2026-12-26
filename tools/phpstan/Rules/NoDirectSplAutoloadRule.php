<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Bans direct spl_autoload_register/unregister inside production sources.
 *
 * @implements Rule<FuncCall>
 */
final class NoDirectSplAutoloadRule implements Rule
{
    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (str_contains($scope->getFile(), '/tests/') || ! $node->name instanceof Name) {
            return [];
        }
        $fn = strtolower($node->name->toString());
        if ($fn === 'spl_autoload_register' || $fn === 'spl_autoload_unregister') {
            return [RuleErrorBuilder::message("Direct {$fn}() is forbidden in production sources; use Composer PSR-4.")->identifier('edufy.noDirectSplAutoload')->build()];
        }

        return [];
    }
}

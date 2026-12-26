<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Forbids Illuminate\Support\Facades\DB calls directly inside module Domain/ layers.
 *
 * @implements Rule<StaticCall>
 */
final class NoDbFacadeInDomainRule implements Rule
{
    public function getNodeType(): string
    {
        return StaticCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! str_contains($scope->getFile(), '/src/Domain/') || ! $node->class instanceof Name) {
            return [];
        }
        if ($node->class->toString() === 'Illuminate\\Support\\Facades\\DB' || $node->class->getLast() === 'DB') {
            return [RuleErrorBuilder::message('DB facade call is forbidden inside Domain/ layer; extract a Domain repository/query contract.')->identifier('edufy.noDbInDomain')->build()];
        }

        return [];
    }
}

<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\Cast\Double;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\Property;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Bans float types/casts/floatval in Money/Price/Quota/Tariff/Billing DTOs & classes (S02/S17).
 *
 * @implements Rule<Node>
 */
final class NoFloatInMoneyOrSchemaRule implements Rule
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $file = $scope->getFile();
        if (! preg_match('/(?:Money|Price|Tariff|Billing|Invoice|Payment|Quota).*\.php$/i', basename($file))) {
            return [];
        }
        if ($node instanceof Double) {
            return [RuleErrorBuilder::message('Float cast is forbidden in money/billing/tariff code.')->identifier('edufy.noFloatInMoney')->build()];
        }
        if ($node instanceof FuncCall && $node->name instanceof Name && in_array(strtolower($node->name->toString()), ['floatval', 'doubleval'], true)) {
            return [RuleErrorBuilder::message('floatval()/doubleval() forbidden in money/billing/tariff code.')->identifier('edufy.noFloatInMoney')->build()];
        }
        if (($node instanceof Property || $node instanceof Param) && $node->type instanceof Identifier && $node->type->toString() === 'float') {
            return [RuleErrorBuilder::message('float type is forbidden in money/billing/tariff code; use integer minor units or decimal string.')->identifier('edufy.noFloatInMoney')->build()];
        }

        return [];
    }
}

<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Bans product-specific literals in chassis packages/* (S17).
 *
 * @implements Rule<String_>
 */
final class NoS17BusinessLiteralsInPackagesRule implements Rule
{
    /** @var list<string> */
    private const array PRODUCT_LITERALS = ['school_id', 'ministry', 'homeroom', 'edufy_student'];

    public function getNodeType(): string
    {
        return String_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $file = $scope->getFile();
        if (! preg_match('#/packages/[^/]+/src/#', $file)) {
            return [];
        }
        $val = strtolower($node->value);
        foreach (self::PRODUCT_LITERALS as $literal) {
            if (str_contains($val, $literal)) {
                return [RuleErrorBuilder::message("Chassis file contains product literal '{$literal}' (S17).")->identifier('edufy.s17ChassisLiteral')->build()];
            }
        }

        return [];
    }
}

<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Ensures any *Problem exception class extends Edufy\Kernel\Problem\DomainProblem.
 *
 * @implements Rule<Class_>
 */
final class NoRawProblemExceptionRule implements Rule
{
    public function getNodeType(): string
    {
        return Class_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node->name === null || ! str_ends_with($node->name->toString(), 'Problem')) {
            return [];
        }
        $extends = $node->extends?->toString() ?? '';
        if ($extends !== '' && str_ends_with($extends, 'DomainProblem')) {
            return [];
        }
        if ($node->name->toString() === 'DomainProblem') {
            return [];
        }

        return [RuleErrorBuilder::message("Problem class {$node->name->toString()} must extend DomainProblem.")->identifier('edufy.rawProblem')->build()];
    }
}

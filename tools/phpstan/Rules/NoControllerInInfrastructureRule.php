<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Forbids HTTP Controllers and FormRequests inside Infrastructure layer.
 *
 * @implements Rule<Class_>
 */
final class NoControllerInInfrastructureRule implements Rule
{
    public function getNodeType(): string
    {
        return Class_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! str_contains($scope->getFile(), '/src/Infrastructure/') || $node->name === null) {
            return [];
        }
        $name = $node->name->toString();
        if (str_ends_with($name, 'Controller') || str_ends_with($name, 'FormRequest')) {
            return [RuleErrorBuilder::message("Class {$name} belongs in Presentation/, not Infrastructure/.")->identifier('edufy.noControllerInInfra')->build()];
        }

        return [];
    }
}

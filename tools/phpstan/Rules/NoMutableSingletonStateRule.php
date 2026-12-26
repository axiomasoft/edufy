<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags mutable static properties holding request/tenant state inside packages/ and modules/.
 *
 * @implements Rule<Class_>
 */
final class NoMutableSingletonStateRule implements Rule
{
    public function getNodeType(): string
    {
        return Class_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $file = $scope->getFile();
        if (str_contains($file, '/tests/')) {
            return [];
        }
        $errors = [];
        foreach ($node->getProperties() as $prop) {
            if (! $prop->isStatic() || $prop->isReadonly()) {
                continue;
            }
            foreach ($prop->props as $p) {
                $name = strtolower($p->name->toString());
                if (preg_match('/(tenant|school|actor|request|currentuser|session)/', $name) === 1) {
                    $errors[] = RuleErrorBuilder::message("Mutable static property \${$p->name->toString()} may leak request/tenant state across requests.")->identifier('edufy.mutableSingletonState')->build();
                }
            }
        }

        return $errors;
    }
}

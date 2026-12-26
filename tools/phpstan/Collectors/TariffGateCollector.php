<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Collectors;

use PhpParser\Node;
use PhpParser\Node\Attribute;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * Collects #[RequiresEntitlement] slots for commercial entitlement parity checks (S14).
 *
 * @implements Collector<Attribute, list<array{slot: string, line: int, file: string}>>
 */
final class TariffGateCollector implements Collector
{
    public function getNodeType(): string
    {
        return Attribute::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if ($node->name->getLast() !== 'RequiresEntitlement') {
            return null;
        }
        $arg = $node->args[0]->value ?? null;
        if (! $arg instanceof String_) {
            return null;
        }

        return [[
            'slot' => $arg->value,
            'line' => $node->getStartLine(),
            'file' => $scope->getFile(),
        ]];
    }
}

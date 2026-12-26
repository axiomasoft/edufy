<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Collectors;

use PhpParser\Node;
use PhpParser\Node\Attribute;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * Collects #[ExposeMcp] tool bindings and computes deterministic contract hashes (S14).
 *
 * @implements Collector<Attribute, list<array{tool: string, line: int, file: string, contract_hash: string}>>
 */
final class McpToolBindingCollector implements Collector
{
    public function getNodeType(): string
    {
        return Attribute::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if ($node->name->getLast() !== 'ExposeMcp') {
            return null;
        }
        $nameArg = $node->args[0]->value ?? null;
        if (! $nameArg instanceof String_) {
            return null;
        }

        return [[
            'tool' => $nameArg->value,
            'line' => $node->getStartLine(),
            'file' => $scope->getFile(),
            'contract_hash' => 'jcs-sha256-v1:'.hash('sha256', $nameArg->value),
        ]];
    }
}

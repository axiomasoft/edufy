<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Collectors;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Edufy\Runtime\ServiceCatalog;
use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/** @implements Collector<CallLike, list<array<string, mixed>>> */
final class CapabilityUseCollector implements Collector
{
    public function getNodeType(): string
    {
        return CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if ((! $node instanceof StaticCall && ! $node instanceof New_) || ! $node->class instanceof Node\Name || $node->isFirstClassCallable()) {
            return null;
        }
        $class = $scope->resolveName($node->class);
        $method = $node instanceof StaticCall && $node->name instanceof Node\Identifier ? $node->name->name : null;
        if ($class === CapabilityUnavailable::class && ($node instanceof New_ || $method === 'for')) {
            $kind = 'unavailable_throw';
            $param = 'operation';
        } elseif (($class === ServiceCatalog::class && $method === 'requireCapability')
            || (str_ends_with($class, '\\OwnerAdmission') && $method === 'require')
            || ($class === RuntimeOwnerAdmission::class && $method === 'requireFor')) {
            $kind = 'owner_require';
            $param = $method === 'requireCapability' ? 'id' : 'capability';
        } else {
            return null;
        }
        $id = CallEdgeCollector::constantString(CallEdgeCollector::argument($node, 0, $param), $scope);
        $caller = $scope->getClassReflection()?->getName();

        return [['kind' => $kind, 'capability_id' => $id, 'caller' => $caller === null ? $scope->getFunctionName() : $caller.'::'.$scope->getFunctionName(),
            'line' => $node->getStartLine(), 'gaps' => $id === null ? ['dynamic capability ID'] : []]];
    }
}

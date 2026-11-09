<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Composition;

use Edufy\Runtime\ServiceCatalog;

final class OwnerAdmission
{
    public static function require(string $capability): void
    {
        ServiceCatalog::requireCapability($capability, 'content');
    }

    public static function resolve(object|false|null $dependency, string $contract): object
    {
        $resolved = is_object($dependency) ? $dependency : app($contract);
        if (! $resolved instanceof $contract) {
            throw new \LogicException('Owner collaborator does not implement '.$contract);
        }

        return $resolved;
    }
}

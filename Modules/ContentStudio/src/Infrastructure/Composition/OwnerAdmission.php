<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Composition;

use App\Runtime\CapabilityUnavailable;
use App\Runtime\CompositionManifest;

final class OwnerAdmission
{
    public static function require(string $capability): void
    {
        if (! app()->bound(CompositionManifest::class)) {
            throw new CapabilityUnavailable($capability, 'content', 'runtime_selection_missing');
        }
        app(CompositionManifest::class)->requireCapability($capability);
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

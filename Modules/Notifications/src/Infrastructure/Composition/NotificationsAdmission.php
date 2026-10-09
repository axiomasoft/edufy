<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Composition;

use App\Runtime\CapabilityUnavailable;
use App\Runtime\CompositionManifest;

final class NotificationsAdmission
{
    public static function require(string $capability): void
    {
        if (! app()->bound(CompositionManifest::class)) {
            throw new CapabilityUnavailable($capability, 'notifications', 'runtime_selection_missing');
        }
        app(CompositionManifest::class)->requireCapability($capability);
    }

    public static function resolve(object|false|null $dependency, string $contract): object
    {
        $resolved = is_object($dependency) ? $dependency : app($contract);
        if (! $resolved instanceof $contract) {
            throw new \LogicException('Notifications collaborator does not implement '.$contract);
        }

        return $resolved;
    }
}

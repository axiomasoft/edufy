<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Composition;

use Edufy\Runtime\ServiceCatalog;

final class NotificationsAdmission
{
    public static function require(string $capability): void
    {
        ServiceCatalog::requireCapability($capability, 'notifications');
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

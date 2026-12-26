<?php

declare(strict_types=1);

namespace Notifications;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for Notifications (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class NotificationsModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'notifications';
    }

    public function serviceId(): string
    {
        return 'notifications';
    }

    public function composerPackage(): string
    {
        return 'edufy/notifications';
    }

    /** @return list<string> */
    public function ownedSchemas(): array
    {
        return ['notifications'];
    }

    /** @return list<class-string> */
    public function operationClasses(): array
    {
        return [];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    /** @return class-string|null */
    public function serviceProviderClass(): ?string
    {
        return NotificationsServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [];
    }

    public function settingsContributors(): array
    {
        return [];
    }
}

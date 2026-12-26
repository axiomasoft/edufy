<?php

declare(strict_types=1);

namespace Platform;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for Platform (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class PlatformModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'platform';
    }

    public function serviceId(): string
    {
        return 'platform';
    }

    public function composerPackage(): string
    {
        return 'edufy/platform';
    }

    /** @return list<string> */
    public function ownedSchemas(): array
    {
        return ['platform'];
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
        return PlatformServiceProvider::class;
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

<?php

declare(strict_types=1);

namespace Marketplace;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for Marketplace (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class MarketplaceModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'marketplace';
    }

    public function serviceId(): string
    {
        return 'commerce';
    }

    public function composerPackage(): string
    {
        return 'edufy/marketplace';
    }

    /** @return list<string> */
    public function ownedSchemas(): array
    {
        return ['commerce'];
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
        return MarketplaceServiceProvider::class;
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

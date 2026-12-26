<?php

declare(strict_types=1);

namespace Government;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for Government (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class GovernmentModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'government';
    }

    public function serviceId(): string
    {
        return 'government';
    }

    public function composerPackage(): string
    {
        return 'edufy/government';
    }

    /** @return list<string> */
    public function ownedSchemas(): array
    {
        return ['government'];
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
        return GovernmentServiceProvider::class;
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

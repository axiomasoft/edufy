<?php

declare(strict_types=1);

namespace Identity;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for Identity (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class IdentityModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'identity';
    }

    public function serviceId(): string
    {
        return 'identity';
    }

    public function composerPackage(): string
    {
        return 'edufy/identity';
    }

    /** @return list<string> */
    public function ownedSchemas(): array
    {
        return ['identity'];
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
        return IdentityServiceProvider::class;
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

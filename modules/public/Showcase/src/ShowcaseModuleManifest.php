<?php

declare(strict_types=1);

namespace Showcase;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for Showcase (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class ShowcaseModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'showcase';
    }

    public function serviceId(): string
    {
        return 'public';
    }

    public function composerPackage(): string
    {
        return 'edufy/showcase';
    }

    /** @return list<string> */
    public function ownedSchemas(): array
    {
        return ['public_portal'];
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
        return ShowcaseServiceProvider::class;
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

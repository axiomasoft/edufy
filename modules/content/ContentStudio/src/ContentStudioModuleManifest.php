<?php

declare(strict_types=1);

namespace ContentStudio;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for ContentStudio (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class ContentStudioModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'content-studio';
    }

    public function serviceId(): string
    {
        return 'content';
    }

    public function composerPackage(): string
    {
        return 'edufy/content-studio';
    }

    /** @return list<string> */
    public function ownedSchemas(): array
    {
        return ['content'];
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
        return ContentStudioServiceProvider::class;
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

<?php

declare(strict_types=1);

namespace Library;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for Library (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class LibraryModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'library';
    }

    public function serviceId(): string
    {
        return 'content';
    }

    public function composerPackage(): string
    {
        return 'edufy/library';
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
        return LibraryServiceProvider::class;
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

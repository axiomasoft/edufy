<?php

declare(strict_types=1);

namespace Files;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for Files (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class FilesModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'files';
    }

    public function serviceId(): string
    {
        return 'files';
    }

    public function composerPackage(): string
    {
        return 'edufy/files';
    }

    /** @return list<string> */
    public function ownedSchemas(): array
    {
        return ['files'];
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
        return FilesServiceProvider::class;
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

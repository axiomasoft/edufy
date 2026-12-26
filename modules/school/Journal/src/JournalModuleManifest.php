<?php

declare(strict_types=1);

namespace Journal;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for Journal (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class JournalModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'journal';
    }

    public function serviceId(): string
    {
        return 'school';
    }

    public function composerPackage(): string
    {
        return 'edufy/journal';
    }

    /** @return list<string> */
    public function ownedSchemas(): array
    {
        return ['school'];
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
        return JournalServiceProvider::class;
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

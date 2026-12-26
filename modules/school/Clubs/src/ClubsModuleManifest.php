<?php

declare(strict_types=1);

namespace Clubs;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for Clubs (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class ClubsModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'clubs';
    }

    public function serviceId(): string
    {
        return 'school';
    }

    public function composerPackage(): string
    {
        return 'edufy/clubs';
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
        return ClubsServiceProvider::class;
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

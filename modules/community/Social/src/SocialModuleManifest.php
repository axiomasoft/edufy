<?php

declare(strict_types=1);

namespace Social;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for Social (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class SocialModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'social';
    }

    public function serviceId(): string
    {
        return 'community';
    }

    public function composerPackage(): string
    {
        return 'edufy/social';
    }

    /** @return list<string> */
    public function ownedSchemas(): array
    {
        return ['community'];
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
        return SocialServiceProvider::class;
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

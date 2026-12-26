<?php

declare(strict_types=1);

namespace Moderation;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for Moderation (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class ModerationModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'moderation';
    }

    public function serviceId(): string
    {
        return 'moderation';
    }

    public function composerPackage(): string
    {
        return 'edufy/moderation';
    }

    /** @return list<string> */
    public function ownedSchemas(): array
    {
        return ['moderation'];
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
        return ModerationServiceProvider::class;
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

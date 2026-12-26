<?php

declare(strict_types=1);

namespace AiCore;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for AiCore (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class AiCoreModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'ai-core';
    }

    public function serviceId(): string
    {
        return 'ai';
    }

    public function composerPackage(): string
    {
        return 'edufy/ai-core';
    }

    /** @return list<string> */
    public function ownedSchemas(): array
    {
        return ['ai'];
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
        return AiCoreServiceProvider::class;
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

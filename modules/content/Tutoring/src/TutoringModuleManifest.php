<?php

declare(strict_types=1);

namespace Tutoring;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for Tutoring (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class TutoringModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'tutoring';
    }

    public function serviceId(): string
    {
        return 'content';
    }

    public function composerPackage(): string
    {
        return 'edufy/tutoring';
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
        return TutoringServiceProvider::class;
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

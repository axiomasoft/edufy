<?php

declare(strict_types=1);

namespace SchoolOrg;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for SchoolOrg (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class SchoolOrgModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'school-org';
    }

    public function serviceId(): string
    {
        return 'school';
    }

    public function composerPackage(): string
    {
        return 'edufy/school-org';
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
        return SchoolOrgServiceProvider::class;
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

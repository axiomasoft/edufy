<?php

declare(strict_types=1);

namespace Timetable;

use Edufy\Sdk\ModuleManifest;

/**
 * Declarative module manifest for Timetable (compiled by tools/bin/manifest-compile).
 * Zero runtime reflection and zero I/O.
 */
final readonly class TimetableModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'timetable';
    }

    public function serviceId(): string
    {
        return 'school';
    }

    public function composerPackage(): string
    {
        return 'edufy/timetable';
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
        return TimetableServiceProvider::class;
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

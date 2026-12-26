<?php

declare(strict_types=1);

namespace Edufy\Sdk;

use Edufy\Sdk\Access\PermissionCatalogContributor;
use Edufy\Sdk\Entity\EntityTypeContributor;
use Edufy\Sdk\Events\ConsumerRegistration;
use Edufy\Sdk\Settings\ModuleSettingsContributor;

/**
 * Single declarative registration contract for every first-party module.
 *
 * Implementations perform ZERO runtime reflection and ZERO I/O:
 * every method returns constant, declarative metadata compiled by `tools/bin/manifest-compile`.
 */
interface ModuleManifest
{
    /** Kebab-case module slug (e.g. `billing`, `content-studio`). */
    public function moduleSlug(): string;

    /** Owning service id (e.g. `school`, `commerce`, `ai`). */
    public function serviceId(): string;

    /** Composer package name (e.g. `vendor/module-slug`). */
    public function composerPackage(): string;

    /** @return list<string> PostgreSQL schemas owned by this module. */
    public function ownedSchemas(): array;

    /** @return list<class-string> Action/Query/Operation classes carrying `#[Operation]`. */
    public function operationClasses(): array;

    /** @return list<ConsumerRegistration> */
    public function eventConsumers(): array;

    /** @return class-string|null */
    public function serviceProviderClass(): ?string;

    /** @return list<class-string<EntityTypeContributor>> */
    public function entityTypeContributors(): array;

    /** @return list<class-string<PermissionCatalogContributor>> */
    public function permissionCatalogContributors(): array;

    /** @return list<class-string<ModuleSettingsContributor>> */
    public function settingsContributors(): array;
}

<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Providers;

use ContentStudio\Infrastructure\Composition\OwnerAdmission;

final readonly class ContentProviderBootstrap
{
    public function __construct(private ProviderRegistry|false|null $registry = null) {}

    public function registerDefaults(): void
    {
        if (OwnerAdmission::resolve($this->registry, ProviderRegistry::class)->isInitialized()) {
            return;
        }

        OwnerAdmission::resolve($this->registry, ProviderRegistry::class)->registerVideo(adapter: new FakeVideoGenAdapter);
        OwnerAdmission::resolve($this->registry, ProviderRegistry::class)->registerTts(adapter: FakeTtsAdapter::ru());
        OwnerAdmission::resolve($this->registry, ProviderRegistry::class)->registerTts(adapter: FakeTtsAdapter::foreign());
    }
}

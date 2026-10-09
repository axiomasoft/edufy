<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Providers;

final readonly class ContentProviderBootstrap
{
    public function __construct(private ProviderRegistry|false|null $registry = null) {}

    public function registerDefaults(): void
    {
        if (\ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \ContentStudio\Infrastructure\Providers\ProviderRegistry::class)->isInitialized()) {
            return;
        }

        \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \ContentStudio\Infrastructure\Providers\ProviderRegistry::class)->registerVideo(adapter: new FakeVideoGenAdapter);
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \ContentStudio\Infrastructure\Providers\ProviderRegistry::class)->registerTts(adapter: FakeTtsAdapter::ru());
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \ContentStudio\Infrastructure\Providers\ProviderRegistry::class)->registerTts(adapter: FakeTtsAdapter::foreign());
    }
}

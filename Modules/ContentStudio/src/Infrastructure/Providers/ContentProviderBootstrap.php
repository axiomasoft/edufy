<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Providers;

final readonly class ContentProviderBootstrap
{
    public function __construct(private ProviderRegistry $registry) {}

    public function registerDefaults(): void
    {
        if ($this->registry->isInitialized()) {
            return;
        }

        $this->registry->registerVideo(adapter: new FakeVideoGenAdapter);
        $this->registry->registerTts(adapter: FakeTtsAdapter::ru());
        $this->registry->registerTts(adapter: FakeTtsAdapter::foreign());
    }
}

<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Providers;

use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Contracts\GenerationResult;
use ContentStudio\Contracts\ProviderDescriptor;
use ContentStudio\Contracts\ProviderResidency;
use ContentStudio\Contracts\VideoGenAdapter;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;

final readonly class FakeVideoGenAdapter implements VideoGenAdapter
{
    public const string ADAPTER_NAME = 'fake_video_foreign';

    public function descriptor(): ProviderDescriptor
    {
        return new ProviderDescriptor(
            adapterName: self::ADAPTER_NAME,
            residency: ProviderResidency::Foreign,
            processingCountries: ['US'],
            supportsVoiceCloning: false,
            capabilities: ['video_gen'],
            performsIdentification: false,
        );
    }

    public function generate(GenerationRequest $request): GenerationResult
    {
        OwnerAdmission::require('content.infrastructure.providers.fakevideogenadapter.generate');

        return new GenerationResult(
            externalRef: 'fake-video-ref',
            storageRef: null,
            metadata: ['module_id' => $request->moduleId],
        );
    }
}

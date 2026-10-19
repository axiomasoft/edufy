<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Providers;

use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Contracts\GenerationResult;
use ContentStudio\Contracts\ProviderDescriptor;
use ContentStudio\Contracts\ProviderResidency;
use ContentStudio\Contracts\TtsAdapter;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;

final readonly class FakeTtsAdapter implements TtsAdapter
{
    public const string ADAPTER_NAME_RU = 'fake_tts_ru';

    public const string ADAPTER_NAME_FOREIGN = 'fake_tts_foreign';

    public function __construct(private ProviderResidency $residency, private string $adapterName) {}

    public static function ru(): self
    {
        return new self(residency: ProviderResidency::Ru, adapterName: self::ADAPTER_NAME_RU);
    }

    public static function foreign(): self
    {
        return new self(residency: ProviderResidency::Foreign, adapterName: self::ADAPTER_NAME_FOREIGN);
    }

    public function descriptor(): ProviderDescriptor
    {
        return new ProviderDescriptor(
            adapterName: $this->adapterName,
            residency: $this->residency,
            processingCountries: $this->residency === ProviderResidency::Ru ? ['RU'] : ['US'],
            supportsVoiceCloning: false,
            capabilities: ['tts'],
            performsIdentification: false,
        );
    }

    public function generate(GenerationRequest $request): GenerationResult
    {
        OwnerAdmission::require('content.infrastructure.providers.fakettsadapter.generate');

        return new GenerationResult(
            externalRef: 'fake-tts-ref',
            storageRef: null,
            metadata: ['module_id' => $request->moduleId],
        );
    }
}
